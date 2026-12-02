<?php

declare(strict_types=1);

namespace App\Tests\Stock\Unit;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Menu\Enum\PricingMode;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Purchasing\Entity\Purchase;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\PurchaseItem;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Enum\PurchaseStatus;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Stock\Entity\Inventory;
use App\Stock\Entity\InventoryItem;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Enum\InventoryStatus;
use App\Stock\Enum\StockMovementType;
use App\Stock\Service\MovementPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MovementPolicyTest extends TestCase
{
    #[DataProvider('validMovements')]
    public function testMovementSignAndProvenanceMatchItsBusinessOperation(StockMovementType $type, string $quantity, ?string $source): void
    {
        $sources = $this->sources();
        MovementPolicy::validate($type, $quantity,
            purchaseItem: $source === 'purchase' ? $sources['purchase'] : null,
            productionBatch: $source === 'production' ? $sources['production'] : null,
            orderIngredient: $source === 'order' ? $sources['order'] : null,
            inventoryItem: $source === 'inventory' ? $sources['inventory'] : null,
            reason: 'Confirmed business operation.',
        );
        $this->addToAssertionCount(1);
    }

    public static function validMovements(): iterable
    {
        yield [StockMovementType::Purchase, '1', 'purchase'];
        yield [StockMovementType::ProductionOutput, '1', 'production'];
        yield [StockMovementType::ProductionInput, '-1', 'production'];
        yield [StockMovementType::Serving, '-1', 'order'];
        yield [StockMovementType::Waste, '-1', null];
        yield [StockMovementType::Waste, '-1', 'order'];
        yield [StockMovementType::InventoryAdjustment, '1', 'inventory'];
        yield [StockMovementType::InventoryAdjustment, '-1', 'inventory'];
    }

    #[DataProvider('invalidMovements')]
    public function testInvalidSignsAndSourcesAreRejected(StockMovementType $type, string $quantity, ?string $source): void
    {
        $sources = $this->sources();
        $this->expectException(BusinessRuleViolation::class);
        MovementPolicy::validate($type, $quantity,
            purchaseItem: $source === 'purchase' ? $sources['purchase'] : null,
            productionBatch: $source === 'production' ? $sources['production'] : null,
            orderIngredient: $source === 'order' ? $sources['order'] : null,
            inventoryItem: $source === 'inventory' ? $sources['inventory'] : null,
            reason: 'Confirmed business operation.',
        );
    }

    public static function invalidMovements(): iterable
    {
        yield 'zero' => [StockMovementType::Waste, '0', null];
        yield 'negative-purchase' => [StockMovementType::Purchase, '-1', 'purchase'];
        yield 'positive-serving' => [StockMovementType::Serving, '1', 'order'];
        yield 'positive-waste' => [StockMovementType::Waste, '1', null];
        yield 'positive-production-input' => [StockMovementType::ProductionInput, '1', 'production'];
        yield 'negative-production-output' => [StockMovementType::ProductionOutput, '-1', 'production'];
        yield 'missing-purchase' => [StockMovementType::Purchase, '1', null];
        yield 'wrong-purchase-source' => [StockMovementType::Purchase, '1', 'inventory'];
        yield 'missing-production' => [StockMovementType::ProductionInput, '-1', null];
        yield 'missing-order' => [StockMovementType::Serving, '-1', null];
        yield 'waste-purchase' => [StockMovementType::Waste, '-1', 'purchase'];
        yield 'missing-inventory' => [StockMovementType::InventoryAdjustment, '1', null];
    }

    public function testMultipleSourceRelationsAreRejected(): void
    {
        $sources = $this->sources();
        $this->expectException(BusinessRuleViolation::class);
        MovementPolicy::validate(StockMovementType::Purchase, '1', purchaseItem: $sources['purchase'], productionBatch: $sources['production'], reason: 'Ambiguous provenance.');
    }

    #[DataProvider('reasonTypes')]
    public function testWasteAndInventoryRequireAnAuditReason(StockMovementType $type): void
    {
        $sources = $this->sources();
        $this->expectException(BusinessRuleViolation::class);
        MovementPolicy::validate($type, '-1', inventoryItem: $type === StockMovementType::InventoryAdjustment ? $sources['inventory'] : null, reason: '  ');
    }

    public static function reasonTypes(): iterable
    {
        yield [StockMovementType::Waste];
        yield [StockMovementType::InventoryAdjustment];
    }

    private function sources(): array
    {
        $actor = new User('Test', 'Manager', 'm@unit.test', 'hash', UserRole::Manager);
        $ingredient = new Ingredient('Raw', IngredientType::Raw, Unit::Gram);
        $purchase = new Purchase('P', new Supplier('Supplier'), PurchaseStatus::Ordered);
        $product = new PurchasedProduct($ingredient, 'Product', '1');
        $dish = new Dish('Dish', 'STARTER', '1', '0', PricingMode::Manual);
        $order = new CustomerOrder('O', new RestaurantTable(1, 4), $actor, OrderStatus::Confirmed);
        $item = new OrderItem($order, $dish, 'Dish', 1, '1', '0', OrderItemStatus::Pending);

        return [
            'purchase' => new PurchaseItem($purchase, $product, '1', '1', '1'),
            'production' => new ProductionBatch($ingredient, $actor, '1', '1', '1'),
            'order' => new OrderIngredient($item, $ingredient, '1', '0'),
            'inventory' => new InventoryItem(new Inventory($actor, 'I', InventoryStatus::Draft), $ingredient, '1', '0'),
        ];
    }
}
