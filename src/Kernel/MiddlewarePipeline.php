<?php

declare(strict_types=1);

namespace Noas\Kernel;

use Closure;
use Noas\Attribute\UseMiddleware;
use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Middleware\MiddlewareInterface;
use RuntimeException;
use Throwable;

final readonly class MiddlewarePipeline
{
    /**
     * @param list<MiddlewareInterface|UseMiddleware> $middlewares
     * @param callable(Request): Response $terminal
     */
    public static function handle(Request $request, array $middlewares, callable $terminal, Container $container): Response
    {
        $pipeline = array_reduce(
            array_reverse($middlewares),
            static function (Closure $next, MiddlewareInterface|UseMiddleware $definition) use ($container): Closure {
                return self::guard(static function (Request $request) use ($definition, $container, $next): Response {
                    $middleware = $definition;
                    if ($definition instanceof UseMiddleware) {
                        $middleware = $definition->args !== []
                            ? new ($definition->middlewareClass)(...$definition->args)
                            : $container->get($definition->middlewareClass);
                    }
                    if (!$middleware instanceof MiddlewareInterface) {
                        throw new RuntimeException('Resolved middleware must implement MiddlewareInterface.');
                    }
                    return $middleware->handle($request, $next);
                });
            },
            self::guard($terminal),
        );
        return $pipeline($request);
    }

    /**
     * @param callable(Request): Response $action
     * @return Closure(Request): Response
     */
    private static function guard(callable $action): Closure
    {
        return static function (Request $request) use ($action): Response {
            try {
                return $action($request);
            } catch (Throwable $error) {
                return ProblemDetails::fromException($error);
            }
        };
    }
}
