<?php

declare(strict_types=1);

namespace App\Menu\Enum;

enum PricingMode: string
{
    case Automatic = 'AUTOMATIC';
    case Manual = 'MANUAL';
}
