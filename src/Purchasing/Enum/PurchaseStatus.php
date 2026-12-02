<?php

declare(strict_types=1);

namespace App\Purchasing\Enum;

enum PurchaseStatus: string
{
    case Draft = 'DRAFT';
    case Ordered = 'ORDERED';
    case Received = 'RECEIVED';
    case Cancelled = 'CANCELLED';
}
