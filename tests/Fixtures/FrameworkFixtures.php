<?php

declare(strict_types=1);

use Noas\Attribute\AuthUser;
use Noas\Attribute\Body;
use Noas\Attribute\Email;
use Noas\Attribute\Length;
use Noas\Attribute\McpTool;
use Noas\Attribute\Query;
use Noas\Attribute\Route;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Http\SseStream;
use Noas\Mcp\ToolAuthorizationInterface;
use Noas\Middleware\BearerTokenMiddleware;
use Noas\Middleware\MiddlewareInterface;
use Noas\Attribute\UseMiddleware;
use Noas\Telemetry\OtelTracer;

final readonly class TestMcpPolicy implements ToolAuthorizationInterface
{
    public function canDiscover(array|object $identity, string $tool): bool
    {
        return true;
    }

    public function canInvoke(array|object $identity, string $tool, array $arguments): bool
    {
        return true;
    }
}

final readonly class TestCreateDto
{
    public function __construct(
        #[Email] public string $email,
        #[Length(min: 3)] public string $name,
    ) {}
}
final readonly class TestQueryDto
{
    public function __construct(
        public int $page = 1,
        public bool $active = false,
    ) {}
}
final readonly class TestUserDto
{
    public function __construct(public int $id, public string $email) {}
}
final readonly class TestController
{
    #[Route(method: 'POST', path: '/api/items')]
    #[McpTool(name: 'create_item', description: 'Creates an item')]
    public function create(#[Body] TestCreateDto $dto): TestCreateDto
    {
        return $dto;
    }
    /** @return array{id: int, page: int, active: bool} */
    #[Route(method: 'GET', path: '/api/items/{id}')]
    public function show(int $id, #[Query] TestQueryDto $query): array
    {
        return ['id' => $id, 'page' => $query->page, 'active' => $query->active];
    }
    /** @return array{id: int, email: string} */
    #[Route(method: 'GET', path: '/api/me')]
    #[UseMiddleware(BearerTokenMiddleware::class)]
    public function me(#[AuthUser] TestUserDto $user): array
    {
        return ['id' => $user->id, 'email' => $user->email];
    }
}
final class TestMcpCounterController
{
    public int $calls = 0;

    #[Route('POST', '/counted-items')]
    #[UseMiddleware(TestThrowMiddleware::class)]
    #[McpTool(name: 'create_item', description: 'Creates an item')]
    public function create(#[Body] TestCreateDto $dto): TestCreateDto
    {
        $this->calls++;
        return $dto;
    }
}
final readonly class TestHiddenMcpController
{
    #[McpTool(name: 'hidden_item', description: 'A hidden tool')]
    public function hidden(): never
    {
        throw new LogicException('Hidden tool must not execute.');
    }
}
final readonly class TestHeaderMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);
        $value = $request->header('x-current');
        return $value === null ? $response : $response->withHeaders(['X-Current' => $value]);
    }
}
final readonly class TestStreamController
{
    #[Route('GET', '/app-stream')]
    public function stream(): SseStream
    {
        return new SseStream(static function (): Generator {
            assert(OtelTracer::getTraceparent() !== null);
            OtelTracer::recordChildSpan('stream-child', 1, 2);
            yield 'update' => ['ok' => true];
        });
    }

    #[Route('GET', '/app-stream-fail')]
    public function fail(): SseStream
    {
        return new SseStream(static function (): Generator {
            yield 'update' => 'first';
            throw new RuntimeException('producer failed');
        });
    }
}
final readonly class TestCaptureController
{
    #[Route('POST', '/body-16')]
    public function capture(): Response
    {
        return new Response('accepted');
    }

    #[Route('POST', '/body-default')]
    public function captureDefault(): Response
    {
        return new Response('accepted');
    }
}
final class TestFailingInputStream
{
    public mixed $context;
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return false;
    }
}
final class TestInputStream
{
    public mixed $context;
    public static string $body = '';
    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }
    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }
    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$body);
    }
    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }
}
final readonly class TestOrderDto
{
    public function __construct(public string $order) {}
}
final readonly class TestOrderMiddleware implements MiddlewareInterface
{
    public function __construct(private string $label) {}
    public function handle(Request $request, callable $next): Response
    {
        $previous = $request->attributes['order'] ?? '';
        assert(is_string($previous));
        $order = $previous . $this->label . '>';
        $response = $next($request->withAttribute('order', $order)->withAttribute('auth', ['order' => $order]));
        return $response->withHeaders(['X-Order' => ($response->headers['x-order'] ?? '') . '<' . $this->label]);
    }
}
final readonly class TestShortCircuitMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        return new Response('short', 418);
    }
}
final readonly class TestThrowMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        throw new RuntimeException('middleware failed', 409);
    }
}
#[UseMiddleware(TestOrderMiddleware::class, args: ['label' => 'C1'])]
#[UseMiddleware(TestOrderMiddleware::class, args: ['label' => 'C2'])]
final readonly class TestOrderController
{
    #[Route('GET', '/order')]
    #[UseMiddleware(TestOrderMiddleware::class, args: ['label' => 'M1'])]
    #[UseMiddleware(TestOrderMiddleware::class, args: ['label' => 'M2'])]
    public function order(#[AuthUser] TestOrderDto $context): Response
    {
        return new Response('handler', 202, ['X-Order' => $context->order . 'handler']);
    }

    #[Route('GET', '/fail')]
    #[UseMiddleware(TestThrowMiddleware::class)]
    public function fail(): never
    {
        throw new LogicException('Controller must not run.');
    }
}
