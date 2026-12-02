<?php

declare(strict_types=1);

namespace App\Menu\Enum;

enum IngredientType: string
{
    case Raw = 'RAW';
    case Prepared = 'PREPARED';
}
