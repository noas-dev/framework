<?php

declare(strict_types=1);

namespace Noas\Mcp;

use Noas\Attribute\Body;
use Noas\Attribute\McpTool;
use Noas\Attribute\Query;
use Noas\Kernel\Container;
use Noas\Validation\DtoValidator;
use Noas\Validation\ValidationException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class McpServer
{
    /** @var array<string, array{controller: class-string, method: ReflectionMethod, description: string, dtoClass: ?class-string}> */
    private array $tools = [];
    /** @param list<class-string> $controllers */
    public function registerControllers(array $controllers): void
    {
        foreach ($controllers as $controllerClass) {
            $reflection = new ReflectionClass($controllerClass);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $attrs = $method->getAttributes(McpTool::class);
                if (empty($attrs)) {
                    continue;
                }
                /** @var McpTool $tool */
                $tool = $attrs[0]->newInstance();
                $dtoClass = null;
                foreach ($method->getParameters() as $param) {
                    if (!empty($param->getAttributes(Body::class)) || !empty($param->getAttributes(Query::class))) {
                        $type = $param->getType();
                        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                            /** @var class-string $dtoClass */
                            $dtoClass = $type->getName();
                        }
                    }
                }
                $this->tools[$tool->name] = [
                    'controller' => $controllerClass,
                    'method' => $method,
                    'description' => $tool->description,
                    'dtoClass' => $dtoClass,
                ];
            }
        }
    }
    /** @param array<array-key, mixed>|object|null $identity */
    public function handleJsonRpc(
        string $rawBody,
        Container $container,
        array|object|null $identity = null,
        ?ToolAuthorizationInterface $authorization = null,
    ): string
    {
        if ($identity === null) {
            throw new RuntimeException('Authentication required.', 401);
        }
        if ($authorization === null) {
            throw new RuntimeException('MCP authorization policy required.', 403);
        }
        /** @var array{jsonrpc?: string, id?: int|string|null, method?: string, params?: array<string, mixed>} $req */
        $req = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        $id = $req['id'] ?? null;
        $rpcMethod = $req['method'] ?? '';
        $params = $req['params'] ?? [];
        try {
            $result = match ($rpcMethod) {
                'initialize' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => ['tools' => (object) []],
                    'serverInfo' => ['name' => 'noas-mcp-server', 'version' => '0.1.0'],
                ],
                'tools/list' => ['tools' => $this->buildToolsManifest($identity, $authorization)],
                'tools/call' => $this->callToolFromParams($params, $container, $identity, $authorization),
                default => throw new RuntimeException("Unsupported MCP method: {$rpcMethod}", -32601),
            };
            return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $error = ['code' => $e->getCode() ?: -32000, 'message' => $e->getMessage()];
            if ($e instanceof ValidationException) {
                $error['data'] = ['errors' => $e->errors];
            }
            return json_encode([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => $error,
            ], JSON_THROW_ON_ERROR);
        }
    }
    /**
     * @param array<array-key, mixed>|object $identity
     * @return list<array<string, mixed>>
     */
    private function buildToolsManifest(array|object $identity, ToolAuthorizationInterface $authorization): array
    {
        $list = [];
        foreach ($this->tools as $name => $meta) {
            if (!$this->canDiscover($authorization, $identity, $name)) {
                continue;
            }
            $list[] = [
                'name' => $name,
                'description' => $meta['description'],
                'inputSchema' => $this->buildJsonSchema($meta['dtoClass']),
            ];
        }
        return $list;
    }
    /**
     * @param ?class-string $dtoClass
     * @return array<string, mixed>
     */
    private function buildJsonSchema(?string $dtoClass): array
    {
        if ($dtoClass === null) {
            return ['type' => 'object', 'properties' => (object) []];
        }
        $reflection = new ReflectionClass($dtoClass);
        $properties = [];
        $required = [];
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
            $type = $prop->getType();
            $jsonType = ($type instanceof ReflectionNamedType) ? match ($type->getName()) {
                'int' => 'integer',
                'float' => 'number',
                'bool' => 'boolean',
                'array' => 'array',
                default => 'string',
            } : 'string';
            $properties[$prop->getName()] = ['type' => $jsonType];
            if (!$prop->hasDefaultValue() && !($type?->allowsNull() ?? false)) {
                $required[] = $prop->getName();
            }
        }
        return [
            'type' => 'object',
            'properties' => empty($properties) ? (object) [] : $properties,
            'required' => $required,
        ];
    }
    /**
     * @param array<string, mixed> $params
     * @param array<array-key, mixed>|object $identity
     * @return array{content: list<array{type: string, text: string}>}
     */
    private function callToolFromParams(
        array $params,
        Container $container,
        array|object $identity,
        ToolAuthorizationInterface $authorization,
    ): array
    {
        $name = $params['name'] ?? '';
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name) || !is_array($arguments)) {
            throw new RuntimeException('Invalid tool name or arguments.', -32602);
        }
        $namedArguments = [];
        foreach ($arguments as $key => $value) {
            if (!is_string($key)) {
                throw new RuntimeException('Tool arguments must be named.', -32602);
            }
            $namedArguments[$key] = $value;
        }
        if (!$this->canDiscover($authorization, $identity, $name)
            || !$this->canInvoke($authorization, $identity, $name, $namedArguments)) {
            throw new RuntimeException('MCP tool access denied.', -32003);
        }
        return $this->callTool($name, $namedArguments, $container);
    }

    /** @param array<array-key, mixed>|object $identity */
    private function canDiscover(ToolAuthorizationInterface $authorization, array|object $identity, string $name): bool
    {
        try {
            $decision = $authorization->canDiscover($identity, $name);
            if (!is_bool($decision)) {
                throw new RuntimeException('Invalid discovery decision.');
            }
            return $decision;
        } catch (Throwable) {
            error_log('MCP authorization policy failed during discovery.');
            throw new RuntimeException('MCP authorization failed.', -32003);
        }
    }

    /**
     * @param array<array-key, mixed>|object $identity
     * @param array<string, mixed> $arguments
     */
    private function canInvoke(ToolAuthorizationInterface $authorization, array|object $identity, string $name, array $arguments): bool
    {
        try {
            $decision = $authorization->canInvoke($identity, $name, $arguments);
            if (!is_bool($decision)) {
                throw new RuntimeException('Invalid invocation decision.');
            }
            return $decision;
        } catch (Throwable) {
            error_log('MCP authorization policy failed during invocation.');
            throw new RuntimeException('MCP authorization failed.', -32003);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>}
     */
    private function callTool(string $name, array $arguments, Container $container): array
    {
        if (!isset($this->tools[$name])) {
            throw new RuntimeException("Unknown MCP tool: {$name}", -32602);
        }
        $meta = $this->tools[$name];
        $controller = $container->get($meta['controller']);
        $args = $meta['dtoClass'] !== null ? [new ($meta['dtoClass'])(...$arguments)] : [];
        if ($args !== []) {
            DtoValidator::validate($args[0]);
        }
        $output = $meta['method']->invokeArgs($controller, $args);
        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]],
        ];
    }
}
