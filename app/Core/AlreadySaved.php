<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/** The same form was sent twice: the first one was saved as record $id. */
final class AlreadySaved extends RuntimeException
{
    public function __construct(public readonly int $id)
    {
        parent::__construct('This was already saved.');
    }
}
