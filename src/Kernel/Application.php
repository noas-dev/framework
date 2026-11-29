<?php

declare(strict_types=1);

namespace Noas\Kernel;

use InvalidArgumentException;
use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Mcp\AnonymousIdentity;
use Noas\Mcp\McpServer;
use Noas\Mcp\ToolAuthorizationInterface;
use Noas\Middleware\CorsMiddleware;
use Noas\Middleware\MiddlewareInterface;
use Noas\Telemetry\OtelTracer;
use RuntimeException;
use Throwable;

final class Application
{
    private Container $container;
    private Router $router;
    private McpServer $mcpServer;
    /** @var list<class-string> */
    private array $controllers = [];
    /** @var list<callable(): bool> */
    private array $healthChecks = [];
    /** @var list<MiddlewareInterface> */
    private array $middlewares;
    public function __construct(
        CorsMiddleware $cors = new CorsMiddleware(),
        private readonly ?ToolAuthorizationInterface $mcpAuthorization = null,
        private readonly int $maxBodyBytes = 1_048_576,
        private readonly ?ToolAuthorizationInterface $mcpAnonymousAuthorization = null,
    )
    {
        if ($maxBodyBytes < 1) {
            throw new InvalidArgumentException('Request body limit must be positive.');
        }
        $this->container = new Container();
        $this->router = new Router();
        $this->mcpServer = new McpServer();
        $this->middlewares = [$cors];
    }
    public function container(): Container
    {
        return $this->container;
    }
    /** @param callable(): bool $check */
    public function addHealthCheck(callable $check): void
    {
        $this->healthChecks[] = $check;
    }
    public function addMiddleware(MiddlewareInterface $middleware): void
    {
        $this->middlewares[] = $middleware;
    }
    /** @param list<class-string> $controllers */
    public function registerControllers(array $controllers): void
    {
        $this->controllers = $controllers;
        $this->router->registerControllers($controllers);
        $this->mcpServer->registerControllers($controllers);
    }
    public function handle(Request $request): Response
    {
        return MiddlewarePipeline::handle($request, $this->middlewares, function (Request $current): Response {
            return match ([$current->method, $current->path]) {
                ['GET', '/healthz'] => $this->handleHealthCheck(),
                ['GET', '/api/_types.ts'] => new Response(
                    (new SchemaGen())->generateTypeScript($this->controllers),
                    headers: ['Content-Type' => 'text/plain; charset=utf-8'],
                ),
                ['POST', '/mcp'] => $this->handleMcp($current),
                default => $this->router->handle($current, $this->container),
            };
        }, $this->container);
    }
    private function handleMcp(Request $request): Response
    {
        if (array_key_exists('auth', $request->attributes)) {
            $identity = $request->attributes['auth'];
            if ((!is_array($identity) && !is_object($identity)) || $identity instanceof AnonymousIdentity) {
                throw new RuntimeException('Authentication required.', 401);
            }
            $authorization = $this->mcpAuthorization;
        } else {
            if ($this->mcpAnonymousAuthorization === null) {
                throw new RuntimeException('Authentication required.', 401);
            }
            $identity = new AnonymousIdentity();
            $authorization = $this->mcpAnonymousAuthorization;
        }
        return new Response($this->mcpServer->handleJsonRpc(
            $request->rawBody,
            $this->container,
            $identity,
            $authorization,
        ));
    }
    public function run(): void
    {
        $span = null;
        $request = null;
        $statusCode = 200;
        try {
            $request = Request::fromGlobals($this->maxBodyBytes);
            $span = OtelTracer::startSpan($request->headers);
            $response = $this->handle($request);
            $traceparent = OtelTracer::getTraceparent();
            if ($traceparent !== null) {
                $response = $response->withHeaders(['traceparent' => $traceparent]);
            }
            $statusCode = $response->status;
            $response->send();
        } catch (Throwable $e) {
            if (headers_sent()) {
                throw $e;
            }
            $response = ProblemDetails::fromException($e);
            $statusCode = $response->status;
            $response->send();
        } finally {
            try {
                if ($span !== null && $request !== null) {
                    OtelTracer::endSpan($span, "{$request->method} {$request->path}", $statusCode);
                }
            } finally {
                OtelTracer::reset();
            }
        }
    }
    private function handleHealthCheck(): Response
    {
        foreach ($this->healthChecks as $check) {
            try {
                if ($check() !== true) {
                    return Response::json(['status' => 'unhealthy'], 503);
                }
            } catch (Throwable) {
                return Response::json(['status' => 'unhealthy'], 503);
            }
        }
        return Response::json(['status' => 'ok']);
    }
}
