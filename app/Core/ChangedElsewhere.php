<?php

declare(strict_types=1);

namespace App\Core;

use DomainException;

/**
 * An edit form was sent for a record that was changed (on another device or in another tab) after
 * the form was opened. Nothing is saved, so the other change is not silently undone.
 */
final class ChangedElsewhere extends DomainException
{
}
