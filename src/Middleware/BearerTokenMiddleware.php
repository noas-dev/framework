<?php

declare(strict_types=1);

namespace Noas\Middleware;

use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use Noas\Security\TokenVerifierInterface;
use RuntimeException;

final readonly class BearerTokenMiddleware implements MiddlewareInterface
{
    public function __construct(
        private TokenVerifierInterface $verifier
    ) {}
    public function handle(Request $request, callable $next): Response
    {
        $authHeader = $request->header('authorization') ?? '';
        if (!str_starts_with($authHeader, 'Bearer ')) {
            return ProblemDetails::fromException(new RuntimeException('Missing or malformed Bearer token.', 401))
                ->withHeaders(['WWW-Authenticate' => 'Bearer']);
        }
        $token = trim(substr($authHeader, 7));
        if ($token === '') {
            return ProblemDetails::fromException(new RuntimeException('Empty Bearer token.', 401))
                ->withHeaders(['WWW-Authenticate' => 'Bearer']);
        }
        $identity = $this->verifier->verify($token);
        if ($identity === null) {
            return ProblemDetails::fromException(new RuntimeException('Invalid or expired token.', 401))
                ->withHeaders(['WWW-Authenticate' => 'Bearer error="invalid_token"']);
        }
        return $next($request->withAttribute('auth', $identity));
    }
}
