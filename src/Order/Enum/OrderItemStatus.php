<?php

declare(strict_types=1);

namespace App\Order\Enum;

enum OrderItemStatus: string
{
    case Pending = 'PENDING';
    case Preparing = 'PREPARING';
    case Ready = 'READY';
    case Served = 'SERVED';
    case Cancelled = 'CANCELLED';
}
