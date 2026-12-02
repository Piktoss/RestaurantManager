<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Order\Entity\OrderIngredient;
use App\Purchasing\Entity\PurchaseItem;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\Decimal;
use App\Stock\Entity\InventoryItem;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Enum\StockMovementType;

final class MovementPolicy
{
    public static function validate(
        StockMovementType $type,
        string $quantity,
        ?PurchaseItem $purchaseItem = null,
        ?ProductionBatch $productionBatch = null,
        ?OrderIngredient $orderIngredient = null,
        ?InventoryItem $inventoryItem = null,
        ?string $reason = null,
    ): void {
        $quantity = Decimal::storage($quantity, 20, 3);
        $sign = Decimal::compare($quantity, '0');
        $sources = (int) ($purchaseItem !== null) + (int) ($productionBatch !== null)
            + (int) ($orderIngredient !== null) + (int) ($inventoryItem !== null);
        $valid = match ($type) {
            StockMovementType::Purchase => $sign > 0 && $purchaseItem !== null && $sources === 1,
            StockMovementType::ProductionOutput => $sign > 0 && $productionBatch !== null && $sources === 1,
            StockMovementType::ProductionInput => $sign < 0 && $productionBatch !== null && $sources === 1,
            StockMovementType::Serving => $sign < 0 && $orderIngredient !== null && $sources === 1,
            StockMovementType::InventoryAdjustment => $sign !== 0 && $inventoryItem !== null && $sources === 1,
            StockMovementType::Waste => $sign < 0 && $sources === (int) ($orderIngredient !== null),
        };
        if (!$valid || $reason === null || trim($reason) === '') {
            throw new BusinessRuleViolation('Invalid stock movement sign, provenance or reason.');
        }
    }
}
