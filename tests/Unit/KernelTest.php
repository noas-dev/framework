<?php

declare(strict_types=1);

use Noas\Attribute\AuthUser;
use Noas\Attribute\Body;
use Noas\Attribute\Query;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Middleware\JsonBodyLimitMiddleware;
use Noas\Middleware\RateLimitMiddleware;
use Noas\Middleware\MiddlewareInterface;
use Noas\Security\TokenVerifierInterface;
use Noas\Attribute\UseMiddleware;
use Noas\Kernel\Container;
use Noas\Kernel\Router;
use Noas\Kernel\MiddlewarePipeline;

return [
        'Pipeline order attributes errors and short circuit' => function (): void {
            $container = new Container();
            $router = new Router();
            $router->registerControllers([TestOrderController::class]);
            $request = new Request('GET', '/order');
            $response = MiddlewarePipeline::handle(
                $request, [new TestOrderMiddleware('G1'), new TestOrderMiddleware('G2')],
                static fn(Request $current): Response => $router->handle($current, $container), $container,
            );
            assert($response->status === 202 && $response->body === 'handler');
            assert($response->headers['x-order'] === 'G1>G2>C1>C2>M1>M2>handler<M2<M1<C2<C1<G2<G1');
            assert($request->attributes === []);
            $failure = $router->handle(new Request('GET', '/fail'), $container);
            assert($failure->status === 409 && $failure->headers['x-order'] === '<C2<C1');
            assert(responseData($failure) === [
                'type' => 'about:blank', 'title' => 'Conflict', 'status' => 409, 'detail' => 'middleware failed',
            ]);
            foreach ([[399, 500], [400, 400], [599, 599], [600, 500]] as [$code, $status]) {
                $mapped = MiddlewarePipeline::handle(
                    $request, [new TestOrderMiddleware('outer')],
                    static fn(Request $current): Response => throw new RuntimeException('terminal failed', $code), $container,
                );
                assert($mapped->status === $status && $mapped->headers['x-order'] === '<outer');
                $problem = responseData($mapped);
                assert($problem['type'] === 'about:blank' && $problem['status'] === $status);
                assert($problem['detail'] === ($status < 500 ? 'terminal failed' : 'An unexpected server error occurred.'));
            }
            $short = MiddlewarePipeline::handle(
                $request, [new TestOrderMiddleware('outer'), new TestShortCircuitMiddleware(), new TestThrowMiddleware()],
                static fn(Request $current): Response => throw new LogicException('Terminal must not run.'), $container,
            );
            assert($short->status === 418 && $short->body === 'short' && $short->headers['x-order'] === '<outer');
            $caught = false;
            try {
                new UseMiddleware(stdClass::class);
            } catch (InvalidArgumentException $error) {
                $caught = str_contains($error->getMessage(), 'MiddlewareInterface');
            }
            assert($caught);
            assert((new ReflectionClass(UseMiddleware::class))->getAttributes(Attribute::class)[0]->newInstance()->flags === (Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE));
        },
        'Native middleware authentication limits and response headers' => function (): void {
            $container = new Container();
            $container->bind(TokenVerifierInterface::class, static fn() => new class implements TokenVerifierInterface {
                /** @return array{id: int, email: string}|null */
                public function verify(string $token): ?array
                {
                    return $token === 'valid-token' ? ['id' => 7, 'email' => 'agent@noas.io'] : null;
                }
            });
            $router = new Router();
            $router->registerControllers([TestController::class]);
            foreach (['', 'Basic token', 'Bearer ', 'Bearer invalid'] as $authorization) {
                $failure = $router->handle(new Request('GET', '/api/me', ['Authorization' => $authorization]), $container);
                assert($failure->status === 401 && str_starts_with($failure->headers['www-authenticate'], 'Bearer'));
                assert(responseData($failure)['status'] === 401 && responseData($failure)['title'] === 'Unauthorized');
                assert($failure->headers['content-type'] === 'application/problem+json');
            }
            $input = new Request('GET', '/api/me', ['Authorization' => 'Bearer valid-token']);
            assert(responseData($router->handle($input, $container)) === ['id' => 7, 'email' => 'agent@noas.io']);
            assert($input->attributes === []);
            $limit = new JsonBodyLimitMiddleware(4);
            assert($limit->handle(new Request('POST', '/', rawBody: '1234'), static fn(Request $r): Response => new Response('ok'))->body === 'ok');
            assert($limit->handle(new Request('POST', '/', rawBody: '12345'), static fn(Request $r): Response => throw new LogicException('Must not run'))->status === 413);
            $path = '/rate-' . bin2hex(random_bytes(8));
            $client = '192.0.2.10';
            $key = 'noas_rl_' . hash('xxh128', $client . '|GET:' . $path);
            try {
                $request = new Request('GET', $path, attributes: ['remote_addr' => $client]);
                $middleware = new RateLimitMiddleware(1, 60);
                $first = MiddlewarePipeline::handle($request, [$middleware], static fn(Request $r): Response => throw new RuntimeException('downstream', 422), $container);
                assert($first->status === 422 && $first->headers['x-ratelimit-limit'] === '1' && $first->headers['x-ratelimit-remaining'] === '0');
                $second = $middleware->handle($request, static fn(Request $r): Response => throw new LogicException('Must not run'));
                assert($second->status === 429 && (int) $second->headers['retry-after'] >= 1);
                assert((int) $second->headers['x-ratelimit-reset'] >= time());
                assert(responseData($second)['status'] === 429 && $second->headers['content-type'] === 'application/problem+json');
            } finally {
                if (function_exists('apcu_enabled') && apcu_enabled()) {
                    apcu_delete($key);
                    apcu_delete($key . '_reset');
                } else {
                    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $key . '.json';
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
        },
        'DI Container auto-wiring & bind' => function (): void {
            $container = new Container();
            $container->bind(stdClass::class, fn() => (object) ['ok' => true]);
            assert($container->get(stdClass::class)->ok === true);
            $middleware = $container->get(JsonBodyLimitMiddleware::class);
            $response = $middleware->handle(
                new Request('POST', '/default-limit', rawBody: '{}'),
                static fn(Request $request): Response => new Response('accepted'),
            );
            assert($response->status === 200 && $response->body === 'accepted');
        },
        'Rate limiter trusts only configured proxy chains' => function (): void {
            foreach ([['not-an-ip'], ['10.0.0.1/33'], ['2001:db8::/129'], ['10.0.0.1/-1'], [123], ['proxy' => '127.0.0.1']] as $invalid) {
                try {
                    new RateLimitMiddleware(trustedProxies: $invalid);
                    throw new LogicException('Expected an invalid proxy configuration.');
                } catch (InvalidArgumentException) {
                }
            }
            $cases = [
                [[], '192.0.2.1', '198.51.100.1', '198.51.100.2', '192.0.2.1'],
                [['10.0.0.0/8'], '10.1.1.2', '198.51.100.55, 203.0.113.7, 10.1.1.3', '203.0.113.7', '203.0.113.7'],
                [['10.0.0.0/8'], '10.1.1.2', 'bad, 203.0.113.7', null, '10.1.1.2'],
                [['10.0.0.0/8'], '10.1.1.2', '10.1.1.3', null, '10.1.1.2'],
                [['2001:db8:ffff::/48'], '2001:db8:ffff::1', '2001:0db8:0001:0000:0000:0000:0000:0001', '2001:db8:1::1', '2001:db8:1::1'],
            ];
            foreach ($cases as [$trusted, $peer, $firstHeader, $secondHeader, $expected]) {
                $path = '/proxy-' . bin2hex(random_bytes(8));
                $key = 'noas_rl_' . hash('xxh128', $expected . '|GET:' . $path);
                $otherKey = 'noas_rl_' . hash('xxh128', '203.0.113.8|GET:' . $path);
                try {
                    $limiter = new RateLimitMiddleware(1, 60, $trusted);
                    $terminal = static fn(Request $request): Response => new Response('ok');
                    $first = new Request('GET', $path, ['X-Forwarded-For' => $firstHeader], attributes: ['remote_addr' => $peer]);
                    $second = new Request('GET', $path, $secondHeader === null ? [] : ['X-Forwarded-For' => $secondHeader], attributes: ['remote_addr' => $peer]);
                    assert($limiter->handle($first, $terminal)->status === 200);
                    assert($limiter->handle($second, $terminal)->status === 429);
                    if ($expected === '203.0.113.7') {
                        $other = new Request('GET', $path, ['X-Forwarded-For' => '203.0.113.8'], attributes: ['remote_addr' => $peer]);
                        assert($limiter->handle($other, $terminal)->status === 200);
                    }
                } finally {
                    foreach ([$key, $otherKey] as $cleanupKey) {
                        if (function_exists('apcu_enabled') && apcu_enabled()) {
                            apcu_delete($cleanupKey);
                            apcu_delete($cleanupKey . '_reset');
                        } else {
                            $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $cleanupKey . '.json';
                            if (is_file($file)) {
                                unlink($file);
                            }
                        }
                    }
                }
            }
        },
        'Router POST + Body DTO Hydration' => function (): void {
            $container = new Container();
            $router = new Router();
            $router->registerControllers([TestController::class]);
            $res = responseData($router->handle(new Request('POST', '/api/items', rawBody: '{"email":"dev@noas.io","name":"Noas"}'), $container));
            assert($res['email'] === 'dev@noas.io');
        },
        'Router Dynamic Params + Query Casting' => function (): void {
            $container = new Container();
            $router = new Router();
            $router->registerControllers([TestController::class]);
            $res = responseData($router->handle(new Request('GET', '/api/items/42', query: ['page' => '3', 'active' => 'true']), $container));
            assert($res['id'] === 42 && $res['page'] === 3 && $res['active'] === true);
        },
        'Bearer Middleware + #[AuthUser] Injection' => function (): void {
            $container = new Container();
            $container->bind(TokenVerifierInterface::class, fn() => new class implements TokenVerifierInterface {
                /** @return array{id: int, email: string}|null */
                public function verify(string $token): ?array
                {
                    return $token === 'valid-token' ? ['id' => 7, 'email' => 'agent@noas.io'] : null;
                }
            });
            $router = new Router();
            $router->registerControllers([TestController::class]);
            $res = responseData($router->handle(new Request('GET', '/api/me', ['Authorization' => 'Bearer valid-token']), $container));
            assert($res['id'] === 7 && $res['email'] === 'agent@noas.io');
        },
];
