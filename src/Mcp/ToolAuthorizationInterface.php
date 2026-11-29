<?php

declare(strict_types=1);

namespace Noas\Mcp;

interface ToolAuthorizationInterface
{
    /**
     * Decisions must be boolean; other values are rejected.
     * @param array<array-key, mixed>|object $identity
     */
    public function canDiscover(array|object $identity, string $tool): mixed;

    /**
     * @param array<array-key, mixed>|object $identity
     * @param array<string, mixed> $arguments
     */
    public function canInvoke(array|object $identity, string $tool, array $arguments): mixed;
}
