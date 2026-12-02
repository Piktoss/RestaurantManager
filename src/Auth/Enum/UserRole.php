<?php

declare(strict_types=1);

namespace App\Auth\Enum;

enum UserRole: string
{
    case Manager = 'MANAGER';
    case Chef = 'CHEF';
    case Waiter = 'WAITER';
}
