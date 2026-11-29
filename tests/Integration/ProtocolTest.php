<?php

declare(strict_types=1);

use Noas\Http\Request;
use Noas\Kernel\Container;
use Noas\Kernel\Router;
use Noas\Kernel\SchemaGen;
use Noas\Kernel\Application;
use Noas\Mcp\AnonymousIdentity;
use Noas\Mcp\McpServer;
use Noas\Mcp\ToolAuthorizationInterface;
use Noas\Middleware\BearerTokenMiddleware;
use Noas\Security\TokenVerifierInterface;

return [
        'Anonymous MCP authorizes tools and arguments on both entrypoints' => function (): void {
            $policy = new class implements ToolAuthorizationInterface {
                public function canDiscover(array|object $identity, string $tool): bool
                {
                    return $identity instanceof AnonymousIdentity && $tool === 'create_item';
                }
                public function canInvoke(array|object $identity, string $tool, array $arguments): bool
                {
                    return $identity instanceof AnonymousIdentity && ($arguments['name'] ?? null) !== 'Denied';
                }
            };
            $controller = new TestMcpCounterController();
            $controllers = [TestMcpCounterController::class, TestHiddenMcpController::class];
            $app = new Application(mcpAnonymousAuthorization: $policy);
            $app->registerControllers($controllers);
            $app->container()->bind(TestMcpCounterController::class, static fn() => $controller);
            $mcp = new McpServer();
            $mcp->registerControllers($controllers);
            $anonymous = new AnonymousIdentity();
            $list = '{"jsonrpc":"2.0","id":1,"method":"tools/list"}';
            $call = static fn(string $tool, string $name): string => json_encode([
                'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => ['email' => 'ai@noas.io', 'name' => $name]],
            ], JSON_THROW_ON_ERROR);
            $entrypoints = [
                static fn(string $body): array => jsonData($mcp->handleJsonRpc($body, $app->container(), $anonymous, $policy)),
                static function (string $body) use ($app): array {
                    $response = $app->handle(new Request('POST', '/mcp', rawBody: $body));
                    assert($response->status === 200);
                    return responseData($response);
                },
            ];
            foreach ($entrypoints as $request) {
                $listed = $request($list);
                assert(is_array($listed['result']) && is_array($listed['result']['tools']));
                assert(count($listed['result']['tools']) === 1 && is_array($listed['result']['tools'][0]));
                assert($listed['result']['tools'][0]['name'] === 'create_item');
                $schema = $listed['result']['tools'][0]['inputSchema'];
                assert(is_array($schema) && is_array($schema['properties']));
                assert(array_keys($schema['properties']) === ['email', 'name']);
                foreach ([['hidden_item', 'Noas'], ['create_item', 'Denied']] as [$tool, $name]) {
                    $denied = $request($call($tool, $name));
                    assert(is_array($denied['error']) && $denied['error']['code'] === -32003 && !isset($denied['result']));
                }
                $allowed = $request($call('create_item', 'Noas'));
                assert(isset($allowed['result']) && !isset($allowed['error']));
            }
            assertToolCalls($controller, 2);
            foreach ([[null, $policy, 401], [$anonymous, null, 403]] as [$identity, $missingPolicy, $status]) {
                try {
                    $mcp->handleJsonRpc($list, $app->container(), $identity, $missingPolicy);
                    throw new LogicException('Expected an MCP access failure.');
                } catch (RuntimeException $error) {
                    assert($error->getCode() === $status);
                }
            }
            $guarded = new Application(mcpAnonymousAuthorization: $policy);
            $guarded->registerControllers($controllers);
            $guarded->addMiddleware(new BearerTokenMiddleware(new class implements TokenVerifierInterface {
                /** @return array<string, mixed>|null */
                public function verify(string $token): ?array
                {
                    return null;
                }
            }));
            $rejected = $guarded->handle(new Request('POST', '/mcp', ['Authorization' => 'Bearer invalid'], rawBody: $list));
            assert($rejected->status === 401);
            assertToolCalls($controller, 2);
        },
        'DTO Validation matches REST and MCP without cross-call state' => function (): void {
            $container = new Container();
            $router = new Router();
            $router->registerControllers([TestController::class]);
            $mcp = new McpServer();
            $identity = ['id' => 1];
            $policy = new TestMcpPolicy();
            $mcp->registerControllers([TestController::class]);
            $invalidCases = [
                [['email' => 'bad-email', 'name' => 'Noas'], ['email']],
                [['email' => 'dev@noas.io', 'name' => 'N'], ['name']],
                [['email' => 'bad-email', 'name' => 'N'], ['email', 'name']],
            ];
            foreach ($invalidCases as $id => [$arguments, $fields]) {
                $response = $router->handle(new Request('POST', '/api/items', rawBody: json_encode($arguments, JSON_THROW_ON_ERROR)), $container);
                $restError = responseData($response);
                assert($response->status === 422 && $restError['type'] === 'about:blank');
                assert($restError['title'] === 'Unprocessable Content' && $restError['status'] === 422);
                assert($restError['detail'] === 'Validation failed.' && is_array($restError['errors']));
                assert(array_keys($restError['errors']) === $fields);
                assert($response->headers['content-type'] === 'application/problem+json');
                $rpc = jsonData($mcp->handleJsonRpc(json_encode([
                    'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call',
                    'params' => ['name' => 'create_item', 'arguments' => $arguments],
                ], JSON_THROW_ON_ERROR), $container, $identity, $policy));
                assert($rpc['id'] === $id && !isset($rpc['result']));
                $rpcError = $rpc['error'];
                assert(is_array($rpcError) && $rpcError['code'] === 422 && $rpcError['message'] === $restError['detail']);
                assert($rpcError['data'] === ['errors' => $restError['errors']]);
            }
            $valid = ['email' => 'dev@noas.io', 'name' => 'Noas'];
            $response = $router->handle(new Request('POST', '/api/items', rawBody: json_encode($valid, JSON_THROW_ON_ERROR)), $container);
            assert($response->status === 200 && responseData($response) === $valid);
            $rpc = jsonData($mcp->handleJsonRpc(json_encode([
                'jsonrpc' => '2.0', 'id' => 'valid', 'method' => 'tools/call',
                'params' => ['name' => 'create_item', 'arguments' => $valid],
            ], JSON_THROW_ON_ERROR), $container, $identity, $policy));
            assert($rpc['id'] === 'valid' && !isset($rpc['error']));
            $result = $rpc['result'];
            assert(is_array($result) && is_array($result['content']) && is_array($result['content'][0]) && is_string($result['content'][0]['text']));
            assert(jsonData($result['content'][0]['text']) === $valid);
        },
        'TypeScript Schema Generator' => function (): void {
            $ts = (new SchemaGen())->generateTypeScript([TestController::class]);
            assert(str_contains($ts, 'export interface TestCreateDto'));
            assert(str_contains($ts, "'POST /api/items'"));
        },
        'MCP JSON-RPC Server (tools/list & tools/call)' => function (): void {
            $container = new Container();
            $mcp = new McpServer();
            $mcp->registerControllers([TestController::class]);
            $listRes = jsonData($mcp->handleJsonRpc('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', $container, ['id' => 1], new TestMcpPolicy()));
            $result = $listRes['result'];
            assert(is_array($result) && is_array($result['tools']) && is_array($result['tools'][0]));
            assert($result['tools'][0]['name'] === 'create_item');
            $callRes = jsonData($mcp->handleJsonRpc('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"create_item","arguments":{"email":"ai@noas.io","name":"Claude"}}}', $container, ['id' => 1], new TestMcpPolicy()));
            $result = $callRes['result'];
            assert(is_array($result) && is_array($result['content']) && is_array($result['content'][0]) && is_string($result['content'][0]['text']));
            assert(str_contains($result['content'][0]['text'], 'ai@noas.io'));
        },
        'MCP authorization isolates identities and fails closed' => function (): void {
            $container = new Container();
            $controller = new TestMcpCounterController();
            $container->bind(TestMcpCounterController::class, static fn() => $controller);
            $router = new Router();
            $router->registerControllers([TestMcpCounterController::class]);
            assert($router->handle(new Request('POST', '/counted-items'), $container)->status === 409);
            $mcp = new McpServer();
            $mcp->registerControllers([TestMcpCounterController::class]);
            $list = '{"jsonrpc":"2.0","id":1,"method":"tools/list"}';
            $call = static fn(string $name): string => json_encode([
                'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => 'create_item', 'arguments' => ['email' => 'dev@noas.io', 'name' => $name]],
            ], JSON_THROW_ON_ERROR);
            foreach ([[null, new TestMcpPolicy(), 401], [['id' => 1], null, 403]] as [$identity, $policy, $code]) {
                try {
                    $mcp->handleJsonRpc($list, $container, $identity, $policy);
                    throw new LogicException('Expected authorization failure.');
                } catch (RuntimeException $error) {
                    assert($error->getCode() === $code);
                }
            }
            $policy = new class implements ToolAuthorizationInterface {
                public function canDiscover(array|object $identity, string $tool): bool
                {
                    if (is_array($identity) && ($identity['id'] ?? null) === 'throw') {
                        throw new RuntimeException('private secret');
                    }
                    return is_array($identity) && ($identity['id'] ?? null) === 'allowed';
                }
                public function canInvoke(array|object $identity, string $tool, array $arguments): bool
                {
                    return ($arguments['name'] ?? null) !== 'Denied';
                }
            };
            $visible = jsonData($mcp->handleJsonRpc($list, $container, ['id' => 'allowed'], $policy));
            assert(is_array($visible['result']) && is_array($visible['result']['tools']) && count($visible['result']['tools']) === 1);
            $hidden = jsonData($mcp->handleJsonRpc($list, $container, ['id' => 'other'], $policy));
            assert(is_array($hidden['result']) && $hidden['result']['tools'] === []);
            foreach ([['other', 'Noas'], ['allowed', 'Denied']] as [$id, $name]) {
                $denied = jsonData($mcp->handleJsonRpc($call($name), $container, ['id' => $id], $policy));
                assert(is_array($denied['error']) && $denied['error']['code'] === -32003 && !isset($denied['result']));
            }
            assertToolCalls($controller, 0);
            $failure = $mcp->handleJsonRpc($list, $container, ['id' => 'throw'], $policy);
            assert(!str_contains($failure, 'private secret') && !str_contains($failure, 'RuntimeException'));
            $invalidPolicy = new class implements ToolAuthorizationInterface {
                public function canDiscover(array|object $identity, string $tool): mixed
                {
                    return 'yes';
                }
                public function canInvoke(array|object $identity, string $tool, array $arguments): mixed
                {
                    return true;
                }
            };
            $invalid = jsonData($mcp->handleJsonRpc($list, $container, ['id' => 'allowed'], $invalidPolicy));
            assert(is_array($invalid['error']) && $invalid['error']['code'] === -32003 && !isset($invalid['result']));
            $invalidInvocation = new class implements ToolAuthorizationInterface {
                public function canDiscover(array|object $identity, string $tool): bool
                {
                    return true;
                }
                public function canInvoke(array|object $identity, string $tool, array $arguments): mixed
                {
                    return 'allow';
                }
            };
            $invalid = jsonData($mcp->handleJsonRpc($call('Noas'), $container, (object) ['id' => 1], $invalidInvocation));
            assert(is_array($invalid['error']) && $invalid['error']['code'] === -32003);
            assertToolCalls($controller, 0);
            $invalidArguments = jsonData($mcp->handleJsonRpc(
                '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"create_item","arguments":42}}',
                $container,
                ['id' => 'allowed'],
                $policy,
            ));
            assert(is_array($invalidArguments['error']) && !isset($invalidArguments['result']));
            assertToolCalls($controller, 0);
            $allowed = jsonData($mcp->handleJsonRpc($call('Noas'), $container, ['id' => 'allowed'], $policy));
            assert(isset($allowed['result']) && !isset($allowed['error']));
            assertToolCalls($controller, 1);
        },
];
