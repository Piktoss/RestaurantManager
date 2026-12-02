<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum Unit: string
{
    case Gram = 'g';
    case Millilitre = 'ml';
    case Piece = 'piece';
}
