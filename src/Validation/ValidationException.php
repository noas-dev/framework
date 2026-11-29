<?php

declare(strict_types=1);

namespace Noas\Validation;

use InvalidArgumentException;

final class ValidationException extends InvalidArgumentException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Validation failed.', 422);
    }
}
