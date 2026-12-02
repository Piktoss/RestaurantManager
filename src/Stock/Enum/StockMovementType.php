<?php

declare(strict_types=1);

namespace App\Stock\Enum;

enum StockMovementType: string
{
    case Purchase = 'PURCHASE';
    case ProductionInput = 'PRODUCTION_INPUT';
    case ProductionOutput = 'PRODUCTION_OUTPUT';
    case Serving = 'SERVING';
    case Waste = 'WASTE';
    case InventoryAdjustment = 'INVENTORY_ADJUSTMENT';
}
