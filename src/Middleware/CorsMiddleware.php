<?php

declare(strict_types=1);

namespace Noas\Middleware;

use InvalidArgumentException;
use Noas\Http\Request;
use Noas\Http\Response;

final readonly class CorsMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string> $allowedOrigins
     * @param list<string> $allowedMethods
     * @param list<string> $allowedHeaders
     */
    public function __construct(
        private array $allowedOrigins = ['*'],
        private array $allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        private array $allowedHeaders = ['Content-Type', 'Authorization', 'X-Request-Id', 'traceparent'],
        private bool $allowCredentials = false,
        private int $maxAge = 0,
    ) {
        foreach ([$allowedOrigins, $allowedMethods, $allowedHeaders] as $values) {
            self::validateList($values);
        }
        if ($maxAge < 0 || ($allowCredentials && in_array('*', $allowedOrigins, true))) {
            throw new InvalidArgumentException('CORS requires nonnegative maxAge and explicit origins when credentials are enabled.');
        }
    }

    public function handle(Request $request, callable $next): Response
    {
        $preflight = strtoupper($request->method) === 'OPTIONS';
        $response = $preflight ? new Response(status: 204) : $next($request);
        $origin = $request->header('origin');
        $wildcard = in_array('*', $this->allowedOrigins, true);
        $headers = [];
        if (!$wildcard) {
            $vary = array_map('trim', explode(',', $response->headers['vary'] ?? ''));
            if (!in_array('*', $vary, true) && !in_array('origin', array_map('strtolower', $vary), true)) {
                $vary[] = 'Origin';
            }
            $headers['Vary'] = implode(', ', array_filter($vary, static fn(string $token): bool => $token !== ''));
        }
        if ($wildcard || ($origin !== null && in_array($origin, $this->allowedOrigins, true))) {
            $headers['Access-Control-Allow-Origin'] = $wildcard ? '*' : $origin;
            $headers['Access-Control-Allow-Methods'] = implode(', ', $this->allowedMethods);
            $headers['Access-Control-Allow-Headers'] = implode(', ', $this->allowedHeaders);
            if ($this->allowCredentials) {
                $headers['Access-Control-Allow-Credentials'] = 'true';
            }
            if ($preflight) {
                $headers['Access-Control-Max-Age'] = (string) $this->maxAge;
            }
        }
        return $response->withHeaders($headers);
    }

    /** @param array<mixed> $values */
    private static function validateList(array $values): void
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException('CORS configuration must use lists.');
        }
        foreach ($values as $value) {
            if (!is_string($value) || $value === '' || strpbrk($value, "\r\n") !== false) {
                throw new InvalidArgumentException('CORS configuration values must be nonempty strings without line breaks.');
            }
        }
    }
}
