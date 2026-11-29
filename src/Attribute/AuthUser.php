<?php

declare(strict_types=1);

namespace Noas\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class AuthUser {}
