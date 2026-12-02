<?php

declare(strict_types=1);

namespace App\Shared\Exception;

/** The entire operation rolled back; the caller may retry it. */
final class RetryableConflict extends BusinessRuleViolation
{
}
