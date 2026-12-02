<?php

declare(strict_types=1);

namespace App\Stock\Enum;

enum InventoryStatus: string
{
    case Draft = 'DRAFT';
    case Validated = 'VALIDATED';
}
