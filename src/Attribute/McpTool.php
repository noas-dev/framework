<?php

declare(strict_types=1);

namespace Noas\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class McpTool
{
    public function __construct(
        public string $name,
        public string $description,
    ) {}
}
