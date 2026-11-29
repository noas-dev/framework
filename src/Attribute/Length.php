<?php

declare(strict_types=1);

namespace Noas\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Length
{
    public function __construct(public int $min = 0, public int $max = PHP_INT_MAX) {}

    public function validate(mixed $value, string $field): ?string
    {
        if (is_string($value)) {
            $len = mb_strlen($value);
            if ($len < $this->min || $len > $this->max) {
                return "Field '{$field}' must be between {$this->min} and {$this->max} characters.";
            }
        }
        return null;
    }
}
