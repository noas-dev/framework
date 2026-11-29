<?php

declare(strict_types=1);

use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Http\SseStream;
use Noas\Kernel\Application;
use Noas\Mcp\AnonymousIdentity;
use Noas\Mcp\ToolAuthorizationInterface;
use Noas\Middleware\BearerTokenMiddleware;
use Noas\Middleware\MiddlewareInterface;
use Noas\Security\TokenVerifierInterface;
use Noas\Telemetry\OtelTracer;

require_once __DIR__ . '/bootstrap.php';

if (PHP_SAPI === 'cli-server') {
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);
    if ($path === '/worker-security-sequence' || $path === '/worker-anonymous-sequence') {
        $anonymousMode = $path === '/worker-anonymous-sequence';
        $policy = new class implements ToolAuthorizationInterface {
            /** @var list<array{id: mixed, trace: ?string}> */
            public array $observed = [];

            public function canDiscover(array|object $identity, string $tool): bool
            {
                $id = is_array($identity) ? ($identity['id'] ?? null) : null;
                $this->observed[] = ['id' => $id, 'trace' => OtelTracer::getTraceparent()];
                return $id === 'allowed';
            }

            public function canInvoke(array|object $identity, string $tool, array $arguments): bool
            {
                return true;
            }
        };
        $anonymousPolicy = new class implements ToolAuthorizationInterface {
            /** @var list<?string> */
            public array $observed = [];

            public function canDiscover(array|object $identity, string $tool): bool
            {
                $this->observed[] = OtelTracer::getTraceparent();
                return $identity instanceof AnonymousIdentity && $tool === 'create_item';
            }

            public function canInvoke(array|object $identity, string $tool, array $arguments): bool
            {
                return ($arguments['name'] ?? null) !== 'Denied';
            }
        };
        $verifier = new class implements TokenVerifierInterface {
            public int $calls = 0;

            /** @return array{id: string}|null */
            public function verify(string $token): ?array
            {
                $this->calls++;
                return in_array($token, ['allowed', 'other'], true) ? ['id' => $token] : null;
            }
        };
        $controller = new TestMcpCounterController();
        $app = new Application(
            mcpAuthorization: $policy,
            maxBodyBytes: 256,
            mcpAnonymousAuthorization: $anonymousMode ? $anonymousPolicy : null,
        );
        $app->registerControllers([TestMcpCounterController::class]);
        $app->container()->bind(TestMcpCounterController::class, static fn() => $controller);
        $bearer = new BearerTokenMiddleware($verifier);
        if ($anonymousMode) {
            $app->addMiddleware(new class($bearer) implements MiddlewareInterface {
                public function __construct(private BearerTokenMiddleware $bearer) {}

                public function handle(Request $request, callable $next): Response
                {
                    return $request->header('authorization') === null
                        ? $next($request)
                        : $this->bearer->handle($request, $next);
                }
            });
        } else {
            $app->addMiddleware($bearer);
        }
        $server = $_SERVER;
        $endpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT');
        if (!stream_wrapper_unregister('php')) {
            throw new RuntimeException('Cannot replace input fixture.');
        }
        try {
            if (!stream_wrapper_register('php', TestInputStream::class)) {
                throw new RuntimeException('Cannot register input fixture.');
            }
            putenv('OTEL_EXPORTER_OTLP_ENDPOINT');
            $run = static function (string $body, ?string $token, string $traceId) use ($app): array {
                $_SERVER = [
                    'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp',
                    'HTTP_TRACEPARENT' => '00-' . $traceId . '-0123456789abcdef-01',
                ];
                if ($token !== null) {
                    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
                }
                TestInputStream::$body = $body;
                ob_start();
                try {
                    $app->run();
                    $output = ob_get_contents();
                    if (!is_string($output)) {
                        throw new RuntimeException('Cannot read worker response.');
                    }
                    return ['status' => http_response_code(), 'body' => jsonData($output), 'traceAfter' => OtelTracer::getTraceparent()];
                } finally {
                    ob_end_clean();
                    header_remove();
                }
            };
            $call = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"create_item","arguments":{"email":"ai@noas.io","name":"Noas"}}}';
            $results = [
                $run($call, 'allowed', str_repeat('a', 32)),
                $run(str_repeat('x', 257), 'other', str_repeat('b', 32)),
                $run($call, null, str_repeat('c', 32)),
                $run($call, 'other', str_repeat('d', 32)),
            ];
            if ($anonymousMode) {
                $results[] = $run(str_replace('"name":"Noas"', '"name":"Denied"', $call), null, str_repeat('e', 32));
                $results[] = $run(str_replace('ai@noas.io', 'invalid', $call), null, str_repeat('f', 32));
            }
            $results[] = $run($call, 'allowed', str_repeat($anonymousMode ? '9' : 'e', 32));
            $types = $app->handle(new Request('GET', '/api/_types.ts'));
            if (!is_string($types->body)) {
                throw new RuntimeException('Expected generated TypeScript.');
            }
            $typescript = $types->body;
        } finally {
            TestInputStream::$body = '';
            $_SERVER = $server;
            stream_wrapper_restore('php');
            putenv($endpoint === false ? 'OTEL_EXPORTER_OTLP_ENDPOINT' : 'OTEL_EXPORTER_OTLP_ENDPOINT=' . $endpoint);
            OtelTracer::reset();
        }
        Response::json([
            'results' => $results, 'observed' => $policy->observed,
            'anonymousObserved' => $anonymousPolicy->observed, 'typescript' => $typescript,
            'verifications' => $verifier->calls, 'calls' => $controller->calls,
        ])->send();
        return;
    }
    if ($path === '/body-16' || $path === '/body-default') {
        $app = $path === '/body-16' ? new Application(maxBodyBytes: 16) : new Application();
        $app->registerControllers([TestCaptureController::class]);
        $app->addMiddleware(new TestHeaderMiddleware());
        try {
            $app->run();
        } finally {
            if (OtelTracer::getTraceparent() !== null) {
                throw new LogicException('Trace state leaked.');
            }
            error_log('body-trace-state-clean');
        }
        return;
    }
    $request = Request::fromGlobals();
    if ($request->path === '/reject/v1/traces') {
        Response::json(['error' => 'collector unavailable'], 503)->send();
        return;
    }
    if ($request->path === '/v1/traces') {
        $file = getenv('NOAS_TEST_TRACES');
        if ($file === false || file_put_contents($file, $request->rawBody . "\n", FILE_APPEND) === false) {
            throw new RuntimeException('Cannot persist test trace payload.');
        }
        Response::json([])->send();
        return;
    }
    if (in_array($request->path, ['/healthz', '/app-stream', '/app-stream-fail', '/capture-failure'], true)) {
        $app = new Application();
        $app->registerControllers([TestStreamController::class]);
        $app->addMiddleware(new TestHeaderMiddleware());
        $captureFailure = $request->path === '/capture-failure';
        if ($captureFailure) {
            stream_wrapper_unregister('php');
            stream_wrapper_register('php', TestFailingInputStream::class);
            set_error_handler(static function (int $severity, string $message): bool {
                error_log('expected-capture-warning: ' . $message);
                return true;
            });
        }
        try {
            $app->run();
        } catch (RuntimeException $error) {
            error_log('surfaced-stream-error: ' . $error->getMessage());
        } finally {
            if ($captureFailure) {
                stream_wrapper_restore('php');
                restore_error_handler();
            }
            if (OtelTracer::getTraceparent() !== null) {
                throw new LogicException('Trace state leaked.');
            }
            error_log('trace-state-clean');
        }
        return;
    }
    $response = match ($request->path) {
        '/empty' => new Response('must not be emitted', 204, ['X-Test' => 'empty']),
        '/problem' => ProblemDetails::fromException(new RuntimeException('Resource not found.', 404)),
        '/stream' => (new Response(new SseStream(static function (): Generator {
            assert(http_response_code() === 202);
            assert(in_array('x-test: composed', headers_list(), true));
            yield 'update' => ['ok' => true];
            yield '' => 'done';
        }), 202))->withHeaders(['X-Test' => 'composed']),
        default => Response::json([
            'method' => $request->method,
            'path' => $request->path,
            'query' => $request->query,
            'body' => $request->rawBody,
            'contentType' => $request->header('content-type'),
        ]),
    };
    $response->send();
    return;
}
