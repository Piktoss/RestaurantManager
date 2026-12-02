<?php

declare(strict_types=1);

namespace App\Purchasing\Enum;

enum AllergenStatus: string
{
    case Unknown = 'UNKNOWN';
    case Known = 'KNOWN';
}
