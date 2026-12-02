<?php

declare(strict_types=1);

namespace App\Order\Enum;

enum BillLineType: string
{
    case Dish = 'DISH';
    case Menu = 'MENU';
}
