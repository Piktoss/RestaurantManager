<?php

declare(strict_types=1);

namespace App\Stock\Exception;

use App\Shared\Exception\BusinessRuleViolation;

final class InsufficientStock extends BusinessRuleViolation
{
}
