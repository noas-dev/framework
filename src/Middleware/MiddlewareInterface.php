<?php

declare(strict_types=1);

namespace Noas\Middleware;

use Noas\Http\Request;
use Noas\Http\Response;

interface MiddlewareInterface
{
    /** @param callable(Request): Response $next */
    public function handle(Request $request, callable $next): Response;
}
