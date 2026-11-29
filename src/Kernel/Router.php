<?php

declare(strict_types=1);

namespace Noas\Kernel;

use Noas\Attribute\AuthUser;
use Noas\Attribute\Body;
use Noas\Attribute\Query;
use Noas\Attribute\Route;
use Noas\Attribute\UseMiddleware;
use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Http\SseStream;
use Noas\Validation\DtoValidator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;

final class Router
{
    /** @var array<string, list<array{pattern: string, controller: class-string, method: ReflectionMethod, middlewares: list<UseMiddleware>}>> */
    private array $routes = [];
    /** @param list<class-string> $controllers */
    public function registerControllers(array $controllers): void
    {
        foreach ($controllers as $controllerClass) {
            $reflection = new ReflectionClass($controllerClass);
            $classMiddlewares = array_map(
                fn($attr) => $attr->newInstance(),
                $reflection->getAttributes(UseMiddleware::class)
            );
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $methodMiddlewares = array_map(
                    fn($attr) => $attr->newInstance(),
                    $method->getAttributes(UseMiddleware::class)
                );
                foreach ($method->getAttributes(Route::class) as $attribute) {
                    /** @var Route $route */
                    $route = $attribute->newInstance();
                    $httpMethod = strtoupper($route->method);
                    $pattern = preg_replace('/{([a-zA-Z0-9_]+)}/', '(?P<$1>[^/]+)', $route->path);
                    $this->routes[$httpMethod][] = [
                        'pattern' => "#^{$pattern}$#",
                        'controller' => $controllerClass,
                        'method' => $method,
                        'middlewares' => [...$classMiddlewares, ...$methodMiddlewares],
                    ];
                }
            }
        }
    }
    public function handle(Request $request, Container $container): Response
    {
        $httpMethod = strtoupper($request->method);
        foreach ($this->routes[$httpMethod] ?? [] as $route) {
            if (preg_match($route['pattern'], $request->path, $matches)) {
                $coreAction = function (Request $current) use ($route, $container, $matches): Response {
                    $controllerInstance = $container->get($route['controller']);
                    $args = $this->resolveMethodArguments($route['method'], $current, $matches);
                    $result = $route['method']->invokeArgs($controllerInstance, $args);
                    return match (true) {
                        $result instanceof Response => $result,
                        $result instanceof SseStream => new Response($result),
                        default => Response::json($result),
                    };
                };
                return MiddlewarePipeline::handle($request, $route['middlewares'], $coreAction, $container);
            }
        }
        return ProblemDetails::fromException(new RuntimeException("Route not found: {$httpMethod} {$request->path}", 404));
    }
    /**
     * @param array<int|string, string> $routeParams
     * @return list<mixed>
     */
    private function resolveMethodArguments(ReflectionMethod $method, Request $request, array $routeParams): array
    {
        $args = [];
        foreach ($method->getParameters() as $param) {
            $paramName = $param->getName();
            $type = $param->getType();
            if (!empty($param->getAttributes(AuthUser::class))) {
                $authUser = $request->attributes['auth'] ?? null;
                if ($authUser === null) {
                    throw new RuntimeException("Unauthorized: #[AuthUser] requires authentication middleware.", 401);
                }
                if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && is_array($authUser)) {
                    /** @var class-string $userClass */
                    $userClass = $type->getName();
                    $authUser = new $userClass(...$authUser);
                }
                $args[] = $authUser;
                continue;
            }
            if (!empty($param->getAttributes(Body::class))) {
                if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    throw new RuntimeException("Parameter #[Body] must be a typed DTO class.");
                }
                $data = json_decode($request->rawBody, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($data)) {
                    throw new RuntimeException('JSON body must contain DTO constructor data.');
                }
                /** @var class-string $dtoClass */
                $dtoClass = $type->getName();
                $dto = new $dtoClass(...$data);
                DtoValidator::validate($dto);
                $args[] = $dto;
                continue;
            }
            if (!empty($param->getAttributes(Query::class))) {
                if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    throw new RuntimeException("Parameter #[Query] must be a typed DTO class.");
                }
                /** @var class-string $dtoClass */
                $dtoClass = $type->getName();
                $dto = $this->hydrateQueryDto($dtoClass, $request->query);
                DtoValidator::validate($dto);
                $args[] = $dto;
                continue;
            }
            if (isset($routeParams[$paramName])) {
                $rawVal = $routeParams[$paramName];
                $args[] = ($type instanceof ReflectionNamedType && $type->getName() === 'int')
                    ? (int) $rawVal
                    : $rawVal;
            }
        }
        return $args;
    }
    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @param array<string, mixed> $queryParams
     * @return T
     */
    private function hydrateQueryDto(string $dtoClass, array $queryParams): object
    {
        $reflection = new ReflectionClass($dtoClass);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return new $dtoClass();
        }
        $typedArgs = [];
        foreach ($constructor->getParameters() as $param) {
            $name = $param->getName();
            if (!array_key_exists($name, $queryParams)) {
                continue;
            }
            $val = $queryParams[$name];
            $type = $param->getType();
            if ($type instanceof ReflectionNamedType && is_scalar($val)) {
                $val = match ($type->getName()) {
                    'int' => (int) $val,
                    'float' => (float) $val,
                    'bool' => filter_var($val, FILTER_VALIDATE_BOOLEAN),
                    'string' => (string) $val,
                    default => $val,
                };
            }
            $typedArgs[$name] = $val;
        }
        return new $dtoClass(...$typedArgs);
    }
}
