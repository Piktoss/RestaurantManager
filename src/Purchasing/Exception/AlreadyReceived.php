<?php

declare(strict_types=1);

namespace App\Purchasing\Exception;

use App\Shared\Exception\BusinessRuleViolation;

final class AlreadyReceived extends BusinessRuleViolation
{
    public function __construct()
    {
        parent::__construct('This purchase was already received.');
    }
}
