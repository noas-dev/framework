<?php

declare(strict_types=1);

use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Mcp\AnonymousIdentity;
use Noas\Mcp\ToolAuthorizationInterface;
use Noas\Middleware\CorsMiddleware;
use Noas\Security\TokenVerifierInterface;
use Noas\Kernel\Application;
use Noas\Telemetry\OtelTracer;

return [
        'MCP anonymous mode is explicit and policies do not cross' => function (): void {
            $anonymousPolicy = new class implements ToolAuthorizationInterface {
                public function canDiscover(array|object $identity, string $tool): bool
                {
                    return $identity instanceof AnonymousIdentity;
                }
                public function canInvoke(array|object $identity, string $tool, array $arguments): bool
                {
                    return $identity instanceof AnonymousIdentity;
                }
            };
            $list = '{"jsonrpc":"2.0","id":1,"method":"tools/list"}';
            $request = new Request('POST', '/mcp', rawBody: $list);
            $authenticated = new Request('POST', '/mcp', rawBody: $list, attributes: ['auth' => ['id' => 1]]);
            $default = new Application(mcpAuthorization: new TestMcpPolicy());
            assert($default->handle($request)->status === 401);
            $anonymousOnly = new Application(mcpAnonymousAuthorization: $anonymousPolicy);
            $anonymousOnly->registerControllers([TestController::class]);
            $response = $anonymousOnly->handle($request);
            $data = responseData($response);
            assert($response->status === 200 && is_array($data['result']) && is_array($data['result']['tools']));
            assert(count($data['result']['tools']) === 1);
            assert($anonymousOnly->handle($authenticated)->status === 403);
            $both = new Application(mcpAuthorization: new TestMcpPolicy(), mcpAnonymousAuthorization: $anonymousPolicy);
            $both->registerControllers([TestController::class]);
            assert(isset(responseData($both->handle($authenticated))['result']));
            assert(isset(responseData($both->handle($request))['result']));
            foreach ([null, 'invalid', new AnonymousIdentity()] as $invalid) {
                $response = $both->handle(new Request('POST', '/mcp', rawBody: $list, attributes: ['auth' => $invalid]));
                assert($response->status === 401);
            }
        },
        'Worker lifecycle emission failures and trace export' => function (): void {
            $previousEndpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT');
            $previousTraceFile = getenv('NOAS_TEST_TRACES');
            $traceFile = tempnam(sys_get_temp_dir(), 'noas-traces-');
            if ($traceFile === false) {
                throw new RuntimeException('Cannot create trace fixture.');
            }
            try {
                putenv('NOAS_TEST_TRACES=' . $traceFile);
                withHttpServer(static function (string $collector) use ($traceFile): void {
                    putenv('OTEL_EXPORTER_OTLP_ENDPOINT=' . $collector);
                    withHttpServer(static function (string $url, string $log) use ($traceFile): void {
                        [$status, $headers, $body] = httpRequest($url . '/app-stream', headers: ['X-Current: current']);
                        assert($status === 200 && $body === "event: update\ndata: {\"ok\":true}\n\n");
                        assert(in_array('x-current: current', $headers, true));
                        $traceHeaders = array_values(array_filter($headers, static fn(string $header): bool => str_starts_with($header, 'traceparent: ')));
                        assert(count($traceHeaders) === 1 && preg_match('/^traceparent: 00-[a-f0-9]{32}-[a-f0-9]{16}-01$/', $traceHeaders[0]) === 1);
                        [$status, , $body] = httpRequest($url . '/app-stream-fail');
                        assert($status === 200 && $body === "event: update\ndata: first\n\n");
                        [$status, $headers, $body] = httpRequest($url . '/capture-failure');
                        assert($status === 500 && jsonData($body)['detail'] === 'An unexpected server error occurred.');
                        assert(in_array('content-type: application/problem+json', $headers, true));
                        [$status, $headers, $body] = httpRequest($url . '/healthz');
                        assert($status === 200 && $body === '{"status":"ok"}' && !in_array('x-current: current', $headers, true));
                        $logContents = file_get_contents($log);
                        assert(is_string($logContents) && str_contains($logContents, 'surfaced-stream-error: producer failed'));
                        assert(str_contains($logContents, 'Unable to read the request body.'));
                        assert(substr_count($logContents, 'trace-state-clean') === 4 && !str_contains($logContents, 'Trace state leaked'));
                        $payloads = file_get_contents($traceFile);
                        assert(is_string($payloads));
                        $lines = array_values(array_filter(explode("\n", $payloads)));
                        assert(count($lines) === 3);
                        $payload = jsonData($lines[0]);
                        $resources = $payload['resourceSpans'];
                        assert(is_array($resources) && is_array($resources[0]) && is_array($resources[0]['scopeSpans']));
                        $scope = $resources[0]['scopeSpans'][0];
                        assert(is_array($scope) && is_array($scope['spans']));
                        $spans = $scope['spans'];
                        assert(count($spans) === 2 && is_array($spans[0]) && is_array($spans[1]));
                        assert($spans[0]['name'] === 'GET /app-stream' && $spans[1]['name'] === 'stream-child');
                        assert($spans[0]['attributes'] === [['key' => 'http.response.status_code', 'value' => ['intValue' => 200]]]);
                        assert($spans[0]['traceId'] === $spans[1]['traceId']);
                        $failure = jsonData($lines[1]);
                        assert(str_contains(json_encode($failure, JSON_THROW_ON_ERROR), '"http.response.status_code","value":{"intValue":200}'));
                    });
                    putenv('OTEL_EXPORTER_OTLP_ENDPOINT=' . $collector . '/reject');
                    $span = OtelTracer::startSpan([]);
                    $caught = false;
                    try {
                        OtelTracer::endSpan($span, 'collector-error', 200);
                    } catch (RuntimeException $error) {
                        $caught = str_contains($error->getMessage(), '503');
                    }
                    assert($caught && OtelTracer::getTraceparent() === null);
                });
                putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:1');
                $span = OtelTracer::startSpan([]);
                $caught = false;
                try {
                    OtelTracer::endSpan($span, "\xB1", 200);
                } catch (JsonException) {
                    $caught = true;
                }
                assert($caught && OtelTracer::getTraceparent() === null);
            } finally {
                putenv($previousEndpoint === false ? 'OTEL_EXPORTER_OTLP_ENDPOINT' : 'OTEL_EXPORTER_OTLP_ENDPOINT=' . $previousEndpoint);
                putenv($previousTraceFile === false ? 'NOAS_TEST_TRACES' : 'NOAS_TEST_TRACES=' . $previousTraceFile);
                OtelTracer::reset();
                unlink($traceFile);
            }
        },
        'Worker reuse isolates auth attributes route captures errors and origins' => function (): void {
            $app = new Application(new CorsMiddleware(['https://app.example']));
            $app->container()->bind(TokenVerifierInterface::class, static fn() => new class implements TokenVerifierInterface {
                /** @return array{id: int, email: string}|null */
                public function verify(string $token): ?array
                {
                    return $token === 'valid-token' ? ['id' => 7, 'email' => 'agent@noas.io'] : null;
                }
            });
            $app->registerControllers([TestController::class]);
            $app->addMiddleware(new TestHeaderMiddleware());
            $input = new Request('GET', '/api/me', ['Origin' => 'https://app.example', 'Authorization' => 'Bearer valid-token', 'X-Current' => 'first']);
            $authenticated = $app->handle($input);
            assert($authenticated->status === 200 && responseData($authenticated)['id'] === 7 && $authenticated->headers['x-current'] === 'first');
            assert($input->attributes === []);
            foreach (['{', 'null', 'true', '"string"', '{"email":42,"name":"Noas"}'] as $body) {
                $response = $app->handle(new Request('POST', '/api/items', ['Origin' => 'https://app.example'], rawBody: $body));
                assert($response->status === 500 && responseData($response)['status'] === 500);
                assert(responseData($response)['detail'] === 'An unexpected server error occurred.');
                assert($response->headers['access-control-allow-origin'] === 'https://app.example');
            }
            $anonymous = $app->handle(new Request('GET', '/api/me', ['Origin' => 'https://other.example']));
            assert($anonymous->status === 401 && !isset($anonymous->headers['access-control-allow-origin'], $anonymous->headers['x-current']));
            $first = responseData($app->handle(new Request('GET', '/api/items/42', query: ['page' => '3', 'active' => 'true'])));
            $second = responseData($app->handle(new Request('GET', '/api/items/7')));
            assert($first === ['id' => 42, 'page' => 3, 'active' => true]);
            assert($second === ['id' => 7, 'page' => 1, 'active' => false]);
            $health = $app->handle(new Request('GET', '/healthz'));
            assert(responseData($health) === ['status' => 'ok'] && !isset($health->headers['x-current'], $health->headers['www-authenticate']));
            assert(OtelTracer::getTraceparent() === null);
        },
        'Application global pipeline builtins and DTO parity' => function (): void {
            $app = new Application(new CorsMiddleware(['https://app.example']), new TestMcpPolicy());
            $app->registerControllers([TestController::class, TestOrderController::class]);
            $app->addMiddleware(new TestOrderMiddleware('G1'));
            $app->addMiddleware(new TestOrderMiddleware('G2'));
            ob_start();
            try {
                $response = $app->handle(new Request('GET', '/order', ['Origin' => 'https://app.example']));
                $output = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            assert($output === '' && OtelTracer::getTraceparent() === null);
            assert($response->headers['x-order'] === 'G1>G2>C1>C2>M1>M2>handler<M2<M1<C2<C1<G2<G1');
            assert($response->headers['access-control-allow-origin'] === 'https://app.example');
            $health = $app->handle(new Request('GET', '/healthz'));
            assert($health->status === 200 && responseData($health) === ['status' => 'ok']);
            assert($health->headers['x-order'] === '<G2<G1');
            $typescript = $app->handle(new Request('GET', '/api/_types.ts'));
            assert(is_string($typescript->body) && str_contains($typescript->body, 'export interface TestCreateDto'));
            assert(str_contains($typescript->body, "'POST /api/items': { query: void; request: TestCreateDto; response: TestCreateDto }"));
            assert($typescript->headers['content-type'] === 'text/plain; charset=utf-8' && $typescript->headers['x-order'] === '<G2<G1');
            foreach (['initialize', 'tools/list', 'tools/call'] as $method) {
                $rpc = $app->handle(new Request('POST', '/mcp', rawBody: json_encode([
                    'jsonrpc' => '2.0', 'id' => 42, 'method' => $method,
                    'params' => ['name' => 'create_item', 'arguments' => ['email' => 'ai@noas.io', 'name' => 'Noas']],
                ], JSON_THROW_ON_ERROR)));
                $data = responseData($rpc);
                assert($rpc->status === 200 && $data['id'] === 42 && isset($data['result']));
                assert($rpc->headers['x-order'] === '<G2<G1');
                if ($method === 'tools/list') {
                    $result = $data['result'];
                    assert(is_array($result) && isset($result['tools']) && is_array($result['tools']));
                    $tool = $result['tools'][0] ?? null;
                    assert(is_array($tool) && is_array($tool['inputSchema']) && is_array($tool['inputSchema']['properties']));
                    assert(array_keys($tool['inputSchema']['properties']) === ['email', 'name']);
                }
                $unsecured = new Application();
                assert($unsecured->handle(new Request('POST', '/mcp', rawBody: '{}'))->status === 401);
                assert($unsecured->handle(new Request('POST', '/mcp', rawBody: '{}', attributes: ['auth' => ['id' => 1]]))->status === 403);
                assert($unsecured->handle(new Request('POST', '/mcp', rawBody: '{}', attributes: ['auth' => 'invalid']))->status === 401);
            }
            $rpcFailure = $app->handle(new Request('POST', '/mcp', rawBody: '{"jsonrpc":"2.0","id":43,"method":"tools/call","params":{"name":"create_item","arguments":{"email":"invalid","name":"Noas"}}}'));
            assert($rpcFailure->status === 200 && $rpcFailure->headers['content-type'] === 'application/json; charset=utf-8');
            $rpcData = responseData($rpcFailure);
            assert($rpcData['jsonrpc'] === '2.0' && $rpcData['id'] === 43 && !isset($rpcData['type']));
            $rpcError = $rpcData['error'];
            assert(is_array($rpcError) && $rpcError['code'] === 422 && is_array($rpcError['data']));
            assert(is_array($rpcError['data']['errors']) && isset($rpcError['data']['errors']['email']));
            assert($rpcFailure->headers['x-order'] === '<G2<G1');
            $malformed = $app->handle(new Request('POST', '/mcp', rawBody: '{'));
            assert($malformed->status === 500 && responseData($malformed)['type'] === 'about:blank');
            assert(responseData($malformed)['detail'] === 'An unexpected server error occurred.');
            $missing = $app->handle(new Request('GET', '/unknown', ['Origin' => 'https://app.example']));
            assert($missing->status === 404 && $missing->headers['access-control-allow-origin'] === 'https://app.example');
            assert($missing->headers['x-order'] === '<G2<G1');
            $preflight = $app->handle(new Request('OPTIONS', '/unknown'));
            assert($preflight->status === 204 && !isset($preflight->headers['x-order']));
            $short = new Application();
            $short->addMiddleware(new TestShortCircuitMiddleware());
            $short->addMiddleware(new TestThrowMiddleware());
            assert($short->handle(new Request('GET', '/healthz'))->status === 418);
            foreach ([static fn(): bool => false, static fn(): bool => throw new RuntimeException('check failed')] as $check) {
                $unhealthy = new Application();
                $unhealthy->addHealthCheck($check);
                $response = $unhealthy->handle(new Request('GET', '/healthz'));
                assert($response->status === 503 && responseData($response) === ['status' => 'unhealthy']);
            }
        },
        'Response HTTP emission and request body capture' => function (): void {
            withHttpServer(static function (string $url): void {
                [$status, $headers, $body] = httpRequest($url . '/stream');
                assert($status === 202 && in_array('x-test: composed', $headers, true));
                assert(in_array('content-type: text/event-stream; charset=utf-8', $headers, true));
                assert($body === "event: update\ndata: {\"ok\":true}\n\ndata: done\n\n");
                [$status, $headers, $body] = httpRequest($url . '/empty');
                assert($status === 204 && $body === '' && in_array('x-test: empty', $headers, true));
                [$status, $headers, $body] = httpRequest($url . '/problem');
                assert($status === 404 && in_array('content-type: application/problem+json', $headers, true));
                assert(jsonData($body) === [
                    'type' => 'about:blank', 'title' => 'Not Found', 'status' => 404, 'detail' => 'Resource not found.',
                ]);
                [$status, , $body] = httpRequest($url . '/capture?page=2', 'POST', '{"ok":true}', ['Content-Type: application/json']);
                assert($status === 200);
                assert(json_decode($body, true, 512, JSON_THROW_ON_ERROR) === [
                    'method' => 'POST', 'path' => '/capture', 'query' => ['page' => '2'],
                    'body' => '{"ok":true}', 'contentType' => 'application/json',
                ]);
            });
        },
        'HTTP body capture rejects excess before middleware and resets tracing' => function (): void {
            withHttpServer(static function (string $url, string $log): void {
                [$status, $headers, $body] = httpRequest($url . '/body-16', 'POST', str_repeat('a', 16), ['X-Current: current']);
                assert($status === 200 && $body === 'accepted' && in_array('x-current: current', $headers, true));
                [$status, $headers, $body] = httpRequest($url . '/body-16', 'POST', str_repeat('b', 17), ['X-Current: current']);
                assert($status === 413 && jsonData($body)['status'] === 413);
                assert(in_array('content-type: application/problem+json', $headers, true) && !in_array('x-current: current', $headers, true));
                [$status, , $body] = httpRequest($url . '/body-default', 'POST', str_repeat('c', 1_048_576));
                assert($status === 200 && $body === 'accepted');
                [$status, , $body] = httpRequest($url . '/body-default', 'POST', str_repeat('d', 1_048_577));
                assert($status === 413 && jsonData($body)['status'] === 413);
                [$status, $headers, $body] = httpRequest($url . '/body-16', 'POST', 'ok');
                assert($status === 200 && $body === 'accepted' && !in_array('x-current: current', $headers, true));
                $logs = file_get_contents($log);
                assert(is_string($logs) && substr_count($logs, 'body-trace-state-clean') === 5 && !str_contains($logs, 'Trace state leaked'));
            });
        },
        'Authenticated MCP capture rejection and worker reuse stay isolated' => function (): void {
            withHttpServer(static function (string $url): void {
                [$status, , $body] = httpRequest($url . '/worker-security-sequence');
                assert($status === 200);
                $data = jsonData($body);
                $results = $data['results'];
                assert(is_array($results) && count($results) === 5);
                foreach ($results as $result) {
                    assert(is_array($result) && $result['traceAfter'] === null);
                }
                [$allowed, $oversized, $anonymous, $denied, $allowedAgain] = $results;
                assert(is_array($allowed['body']) && $allowed['status'] === 200 && isset($allowed['body']['result']));
                assert(is_array($oversized['body']) && $oversized['status'] === 413 && $oversized['body']['status'] === 413);
                assert(is_array($anonymous['body']) && $anonymous['status'] === 401 && $anonymous['body']['status'] === 401);
                assert(is_array($denied['body']) && is_array($denied['body']['error']) && $denied['status'] === 200 && $denied['body']['error']['code'] === -32003);
                assert(is_array($allowedAgain['body']) && $allowedAgain['status'] === 200 && isset($allowedAgain['body']['result']));
                assert($data['verifications'] === 3 && $data['calls'] === 2);
                $observed = $data['observed'];
                assert(is_array($observed) && count($observed) === 3);
                foreach ([['allowed', 'a'], ['other', 'd'], ['allowed', 'e']] as $index => [$id, $trace]) {
                    $observation = $observed[$index];
                    assert(is_array($observation) && $observation['id'] === $id && is_string($observation['trace']));
                    assert(str_starts_with($observation['trace'], '00-' . str_repeat($trace, 32) . '-'));
                }
            });
        },
        'Anonymous MCP worker reuse preserves identity tracing and DTO contracts' => function (): void {
            withHttpServer(static function (string $url): void {
                [$status, , $body] = httpRequest($url . '/worker-anonymous-sequence');
                assert($status === 200);
                $data = jsonData($body);
                $results = $data['results'];
                assert(is_array($results) && count($results) === 7);
                foreach ($results as $result) {
                    assert(is_array($result) && is_array($result['body']) && $result['traceAfter'] === null);
                }
                [$authenticated, $oversized, $anonymous, $denied, $anonymousDenied, $invalidDto, $authenticatedAgain] = $results;
                assert($authenticated['status'] === 200 && isset($authenticated['body']['result']));
                assert($oversized['status'] === 413 && $oversized['body']['status'] === 413);
                assert($anonymous['status'] === 200 && isset($anonymous['body']['result']));
                assert(is_array($denied['body']['error']) && $denied['body']['error']['code'] === -32003);
                assert(is_array($anonymousDenied['body']['error']) && $anonymousDenied['body']['error']['code'] === -32003);
                assert(is_array($invalidDto['body']['error']) && $invalidDto['body']['error']['code'] === 422);
                assert(is_array($invalidDto['body']['error']['data']) && is_array($invalidDto['body']['error']['data']['errors']));
                assert(isset($invalidDto['body']['error']['data']['errors']['email']));
                assert($authenticatedAgain['status'] === 200 && isset($authenticatedAgain['body']['result']));
                assert($data['verifications'] === 3 && $data['calls'] === 3);
                assert(is_string($data['typescript']) && str_contains($data['typescript'], 'export interface TestCreateDto'));
                assert(str_contains($data['typescript'], "'POST /counted-items': { query: void; request: TestCreateDto; response: TestCreateDto }"));
                $observed = $data['observed'];
                assert(is_array($observed) && count($observed) === 3);
                foreach ([['allowed', 'a'], ['other', 'd'], ['allowed', '9']] as $index => [$id, $trace]) {
                    $observation = $observed[$index];
                    assert(is_array($observation) && $observation['id'] === $id && is_string($observation['trace']));
                    assert(str_starts_with($observation['trace'], '00-' . str_repeat($trace, 32) . '-'));
                }
                $anonymousObserved = $data['anonymousObserved'];
                assert(is_array($anonymousObserved) && count($anonymousObserved) === 3);
                foreach (['c', 'e', 'f'] as $index => $trace) {
                    assert(is_string($anonymousObserved[$index]));
                    assert(str_starts_with($anonymousObserved[$index], '00-' . str_repeat($trace, 32) . '-'));
                }
            });
        },
];
