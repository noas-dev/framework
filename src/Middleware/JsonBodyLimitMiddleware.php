<?php

declare(strict_types=1);

namespace Noas\Middleware;

use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use RuntimeException;

final readonly class JsonBodyLimitMiddleware implements MiddlewareInterface
{
    public function __construct(
        private int $maxBytes = 1_048_576
    ) {}
    public function handle(Request $request, callable $next): Response
    {
        if (strlen($request->rawBody) > $this->maxBytes) {
            return ProblemDetails::fromException(new RuntimeException('Request payload exceeds maximum allowed size.', 413));
        }
        return $next($request);
    }
}
