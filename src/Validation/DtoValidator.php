<?php

declare(strict_types=1);

namespace Noas\Validation;

use LogicException;
use ReflectionClass;

final readonly class DtoValidator
{
    public static function validate(object $dto): void
    {
        $reflection = new ReflectionClass($dto);
        $errors = [];
        foreach ($reflection->getProperties() as $prop) {
            $value = $prop->getValue($dto);
            foreach ($prop->getAttributes() as $attr) {
                $validator = $attr->newInstance();
                if (method_exists($validator, 'validate')) {
                    $error = $validator->validate($value, $prop->getName());
                    if ($error !== null) {
                        if (!is_string($error)) {
                            throw new LogicException('DTO validation messages must be strings or null.');
                        }
                        $errors[$prop->getName()][] = $error;
                    }
                }
            }
        }
        if (!empty($errors)) {
            throw new ValidationException($errors);
        }
    }
}
