<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/** The stock changed (a sale, a stock in...) after the admin looked at it, so a count based on it is out of date. */
final class StaleStock extends DomainException
{
    public function __construct(public readonly int $currentQty)
    {
        parent::__construct('The system stock is now ' . number_format($currentQty)
            . ' (it changed after you opened this form). Check your count, then save again.');
    }
}
