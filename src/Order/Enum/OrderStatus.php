<?php

declare(strict_types=1);

namespace App\Order\Enum;

enum OrderStatus: string
{
    case Draft = 'DRAFT';
    case Confirmed = 'CONFIRMED';
    case Closed = 'CLOSED';
    case Cancelled = 'CANCELLED';
}
