<?php

declare(strict_types=1);

use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Http\SseStream;
use Noas\Kernel\Application;
use Noas\Middleware\CorsMiddleware;

return [
        'Problem Details format status and internal logging' => function (): void {
            $previousLog = ini_get('error_log');
            if ($previousLog === false) {
                throw new RuntimeException('Cannot read problem logging configuration.');
            }
            $log = tempnam(sys_get_temp_dir(), 'noas-problems-');
            if ($log === false) {
                throw new RuntimeException('Cannot prepare problem logging fixture.');
            }
            try {
                if (ini_set('error_log', $log) === false) {
                    throw new RuntimeException('Cannot configure problem logging fixture.');
                }
                foreach ([401 => 'Unauthorized', 404 => 'Not Found', 413 => 'Content Too Large', 422 => 'Unprocessable Content', 429 => 'Too Many Requests', 499 => 'Client Error'] as $status => $title) {
                    $response = ProblemDetails::fromException(new RuntimeException('Public explanation.', $status));
                    assert($response->status === $status && $response->headers['content-type'] === 'application/problem+json');
                    assert(responseData($response) === [
                        'type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => 'Public explanation.',
                    ]);
                }
                foreach ([0 => 500, 503 => 503, 599 => 599] as $code => $status) {
                    $response = ProblemDetails::fromException(new RuntimeException('private-database-details-' . $code, $code));
                    $problem = responseData($response);
                    assert($response->status === $status && $problem['status'] === $status);
                    assert($problem['type'] === 'about:blank' && $problem['detail'] === 'An unexpected server error occurred.');
                    assert(is_string($response->body) && !str_contains($response->body, 'private-database-details'));
                    assert(!str_contains($response->body, RuntimeException::class));
                }
                $diagnostics = file_get_contents($log);
                assert(is_string($diagnostics));
                foreach ([0, 503, 599] as $code) {
                    assert(str_contains($diagnostics, 'private-database-details-' . $code));
                }
            } finally {
                ini_set('error_log', $previousLog);
                unlink($log);
            }
        },
        'CORS policies preflight variation and validation' => function (): void {
            $terminal = static fn(Request $request): Response => new Response('payload', 202, ['Vary' => 'Accept-Encoding', 'X-Keep' => 'yes']);
            $cors = new CorsMiddleware(['https://app.example'], ['POST'], ['Content-Type'], true, 600);
            foreach (['https://app.example', 'https://other.example', null] as $origin) {
                $headers = $origin === null ? [] : ['Origin' => $origin];
                $response = $cors->handle(new Request('GET', '/', $headers), $terminal);
                assert($response->status === 202 && $response->body === 'payload' && $response->headers['x-keep'] === 'yes');
                assert($response->headers['vary'] === 'Accept-Encoding, Origin');
                if ($origin === 'https://app.example') {
                    assert($response->headers['access-control-allow-origin'] === $origin && $response->headers['access-control-allow-credentials'] === 'true');
                } else {
                    assert(!isset($response->headers['access-control-allow-origin'], $response->headers['access-control-allow-credentials']));
                }
            }
            $star = $cors->handle(new Request('GET', '/'), static fn(Request $r): Response => new Response(headers: ['Vary' => '*']));
            assert($star->headers['vary'] === '*');
            $existing = $cors->handle(new Request('GET', '/'), static fn(Request $r): Response => new Response(headers: ['Vary' => 'origin, Accept']));
            assert($existing->headers['vary'] === 'origin, Accept');
            $preflight = $cors->handle(new Request('OPTIONS', '/unknown', [
                'Origin' => 'https://app.example', 'Access-Control-Request-Method' => 'DELETE', 'Access-Control-Request-Headers' => 'X-Unsupported',
            ]), static fn(Request $r): Response => throw new LogicException('Preflight must short-circuit.'));
            assert($preflight->status === 204 && $preflight->body === '');
            assert($preflight->headers['access-control-allow-methods'] === 'POST' && $preflight->headers['access-control-allow-headers'] === 'Content-Type');
            assert($preflight->headers['access-control-max-age'] === '600' && $preflight->headers['vary'] === 'Origin');
            foreach ([[], ['Origin' => 'https://other.example']] as $headers) {
                $response = $cors->handle(new Request('OPTIONS', '/unknown', $headers), $terminal);
                assert($response->status === 204 && $response->body === '' && $response->headers['vary'] === 'Origin');
                assert(!isset($response->headers['access-control-allow-origin']));
            }
            $default = (new CorsMiddleware())->handle(new Request('OPTIONS', '/'), $terminal);
            assert($default->headers['access-control-allow-origin'] === '*');
            assert($default->headers['access-control-allow-methods'] === 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
            assert($default->headers['access-control-allow-headers'] === 'Content-Type, Authorization, X-Request-Id, traceparent');
            assert(!isset($default->headers['access-control-allow-credentials']));
            foreach ([
                ['allowCredentials' => true], ['maxAge' => -1], ['allowedOrigins' => [123]],
                ['allowedHeaders' => ["X-Test\r\nInjected: true"]], ['allowedMethods' => ['']],
            ] as $arguments) {
                $caught = false;
                try {
                    (new ReflectionClass(CorsMiddleware::class))->newInstanceArgs($arguments);
                } catch (InvalidArgumentException) {
                    $caught = true;
                }
                assert($caught);
            }
        },
        'Response immutable composition and JSON errors' => function (): void {
            $original = Response::json(['message' => 'ok'], 201, ['Content-Type' => 'application/custom', 'X-First' => 'one']);
            $copy = $original->withHeaders(['CONTENT-TYPE' => 'text/plain', 'X-Second' => 'two']);
            assert($original !== $copy && $copy->body === '{"message":"ok"}' && $copy->status === 201);
            assert($original->headers['content-type'] === 'application/custom' && !isset($original->headers['x-second']));
            assert($copy->headers === ['content-type' => 'text/plain', 'x-first' => 'one', 'x-second' => 'two']);
            foreach ([
                static function () use ($original): void { (new ReflectionProperty($original, 'status'))->setValue($original, 500); },
                static function () use ($original): void { (new ReflectionProperty($original, 'headers'))->setValue($original, ['test' => 'changed']); },
            ] as $mutate) {
                $caught = false;
                try {
                    $mutate();
                } catch (Error) {
                    $caught = true;
                }
                assert($caught);
            }
            $caught = false;
            try {
                Response::json(INF);
            } catch (JsonException) {
                $caught = true;
            }
            assert($caught);
            $started = false;
            $stream = new SseStream(static function () use (&$started): Generator {
                $started = true;
                yield 'update' => ['ok' => true];
            });
            $response = (new Response($stream))->withHeaders(['X-Stream' => 'yes']);
            assert(!$started && $response->body === $stream);
            assert($response->headers['content-type'] === 'text/event-stream; charset=utf-8');
            assert($response->headers['x-stream'] === 'yes' && $response->headers['x-accel-buffering'] === 'no');
        },
        'Request immutable values and globals' => function (): void {
            $request = new Request('POST', '/items', ['Authorization' => 'Bearer token'], ['page' => '2'], 'body', ['auth' => ['id' => 1]]);
            $copy = $request->withAttribute('auth', ['id' => 2]);
            assert($request->headers === ['authorization' => 'Bearer token']);
            assert($request->header('AUTHORIZATION') === 'Bearer token' && $request->header('missing') === null);
            assert($copy !== $request && $copy->attributes['auth'] === ['id' => 2] && $request->attributes['auth'] === ['id' => 1]);
            assert([$copy->method, $copy->path, $copy->headers, $copy->query, $copy->rawBody] === ['POST', '/items', $request->headers, ['page' => '2'], 'body']);
            foreach ([
                static function () use ($request): void { (new ReflectionProperty($request, 'path'))->setValue($request, '/changed'); },
                static function () use ($request): void { (new ReflectionProperty($request, 'attributes'))->setValue($request, []); },
            ] as $mutate) {
                $caught = false;
                try {
                    $mutate();
                } catch (Error) {
                    $caught = true;
                }
                assert($caught);
            }
            $server = $_SERVER;
            $query = $_GET;
            try {
                $_SERVER = ['REQUEST_METHOD' => 'post', 'REQUEST_URI' => '/items?page=2', 'HTTP_AUTHORIZATION' => 'Bearer current', 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '0', 'REMOTE_ADDR' => '192.0.2.1'];
                $_GET = ['page' => '2'];
                $captured = Request::fromGlobals();
                assert($captured->method === 'POST' && $captured->path === '/items' && $captured->query === ['page' => '2']);
                assert($captured->header('authorization') === 'Bearer current' && $captured->header('content-type') === 'application/json');
                assert($captured->header('content-length') === '0' && $captured->attributes['remote_addr'] === '192.0.2.1');
                $_SERVER = [];
                $_GET = [];
                $empty = Request::fromGlobals();
                assert($empty->method === 'GET' && $empty->path === '/' && $empty->headers === [] && $empty->query === []);
                assert(!isset($empty->attributes['auth']));
            } finally {
                $_SERVER = $server;
                $_GET = $query;
            }
        },
        'Request capture enforces configured body limits' => function (): void {
            foreach ([0, -1] as $limit) {
                foreach ([static fn() => new Application(maxBodyBytes: $limit), static fn() => Request::fromGlobals($limit)] as $create) {
                    try {
                        $create();
                        throw new LogicException('Expected an invalid body limit.');
                    } catch (InvalidArgumentException) {
                    }
                }
            }
            $server = $_SERVER;
            if (!stream_wrapper_unregister('php')) {
                throw new RuntimeException('Cannot replace input fixture.');
            }
            try {
                if (!stream_wrapper_register('php', TestInputStream::class)) {
                    throw new RuntimeException('Cannot register input fixture.');
                }
                foreach ([[], ['CONTENT_LENGTH' => '1']] as $headers) {
                    $_SERVER = $headers;
                    TestInputStream::$body = str_repeat('a', 16);
                    assert(Request::fromGlobals(16)->rawBody === TestInputStream::$body);
                    TestInputStream::$body = str_repeat('b', 17);
                    try {
                        Request::fromGlobals(16);
                        throw new LogicException('Expected an oversized body.');
                    } catch (RuntimeException $error) {
                        assert($error->getCode() === 413);
                    }
                }
                TestInputStream::$body = str_repeat('x', 1_048_576);
                assert(strlen(Request::fromGlobals()->rawBody) === 1_048_576);
                TestInputStream::$body .= 'x';
                try {
                    Request::fromGlobals();
                    throw new LogicException('Expected the default body limit.');
                } catch (RuntimeException $error) {
                    assert($error->getCode() === 413);
                }
            } finally {
                TestInputStream::$body = '';
                $_SERVER = $server;
                stream_wrapper_restore('php');
            }
        },
];
