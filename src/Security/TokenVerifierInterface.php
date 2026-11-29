<?php
declare(strict_types=1);

namespace Noas\Security;

interface TokenVerifierInterface
{
    /**
     * @return array<string, mixed>|object|null
     */
    public function verify(string $token): array|object|null;
}
