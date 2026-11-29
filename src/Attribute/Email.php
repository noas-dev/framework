<?php

declare(strict_types=1);

namespace Noas\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Email
{
    public function validate(mixed $value, string $field): ?string
    {
        if ($value !== null && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return "Field '{$field}' must be a valid email address.";
        }
        return null;
    }
}
