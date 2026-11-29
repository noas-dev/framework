<?php

declare(strict_types=1);

namespace Noas\Attribute;

use Attribute;
use InvalidArgumentException;
use Noas\Middleware\MiddlewareInterface;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class UseMiddleware
{
    /**
     * @param class-string $middlewareClass
     * @param array<string, mixed> $args
     */
    public function __construct(
        public string $middlewareClass,
        public array $args = [],
    ) {
        if (!is_subclass_of($middlewareClass, MiddlewareInterface::class)) {
            throw new InvalidArgumentException("Middleware {$middlewareClass} must implement MiddlewareInterface.");
        }
    }
}
