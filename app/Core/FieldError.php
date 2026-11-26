<?php

declare(strict_types=1);

namespace App\Core;

use DomainException;

/** A problem with one form field (for example a duplicate name), shown under that field. */
final class FieldError extends DomainException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
