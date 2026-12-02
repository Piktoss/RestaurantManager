<?php

declare(strict_types=1);

namespace App\Tests\Order\Support;

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Menu\Service\MenuService;
use App\Menu\Service\PricingService;
use App\Menu\Service\RecipeService;
use App\Order\Entity\RestaurantTable;
use App\Order\Service\OrderItemWorkflow;
use App\Order\Service\OrderService;
use App\Purchasing\Service\PurchaseService;
use App\Purchasing\Service\PurchasingCatalogService;
use App\Shared\Enum\Unit;
use App\Tests\Shared\Support\BusinessTestCase;
use Symfony\Component\Clock\MockClock;

abstract class OrderTestCase extends BusinessTestCase
{
    protected MockClock $clock;
    private int $tableNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-02T09:00:00Z');
        self::getContainer()->set('clock', $this->clock);
    }

    protected function stockedIngredient(User $manager, string $quantity = '1000', string $price = '10', string $name = 'Raw'): Ingredient
    {
        $ingredient = $this->recipes()->createIngredient($manager, $name, IngredientType::Raw, Unit::Gram);
        $catalog = self::getContainer()->get(PurchasingCatalogService::class);
        $supplier = $catalog->saveSupplier($manager, null, 'Supplier');
        $product = $catalog->saveProduct($manager, null, $ingredient->getId(), 'Product', $quantity, Unit::Gram);
        $purchases = self::getContainer()->get(PurchaseService::class);
        $purchase = $purchases->create($manager, $supplier->getId(), [['productId' => $product->getId(), 'quantity' => '1', 'unitPrice' => $price]]);
        $purchases->order($manager, $purchase->getId());
        $purchases->receive($manager, $purchase->getId());

        return $ingredient;
    }

    protected function dish(User $manager, int $ingredientId, string $quantity = '10', string $category = 'MAIN_COURSE', string $price = '65', string $name = 'Dish'): Dish
    {
        return $this->recipes()->createDish($manager, $name, $category, $price, recipe: 'Cook direct stocked ingredients.', ingredients: [$ingredientId => $quantity], active: true);
    }

    /** @return array{menuId: int, dishIds: list<int>} */
    protected function menu(User $manager, int $ingredientId, string $quantity = '10', string $price = '150'): array
    {
        $ids = [];
        foreach (['STARTER' => '30', 'MAIN_COURSE' => '65', 'DESSERT' => '25'] as $category => $dishPrice) {
            $ids[] = $this->dish($manager, $ingredientId, $quantity, $category, $dishPrice, 'Dish ' . $category)->getId();
        }
        $menu = self::getContainer()->get(MenuService::class)->create($manager, 'Menu complet', $price, $ids, true);

        return ['menuId' => $menu->getId(), 'dishIds' => $ids];
    }

    protected function table(bool $active = true): RestaurantTable
    {
        $table = new RestaurantTable(++$this->tableNumber, 4, $active);
        $this->save($table);

        return $table;
    }

    protected function fulfill(User $chef, User $waiter, int $itemId): void
    {
        $this->workflow()->start($chef, $itemId);
        $this->workflow()->ready($chef, $itemId);
        $this->workflow()->serve($waiter, $itemId);
    }

    protected function recipes(): RecipeService
    {
        return self::getContainer()->get(RecipeService::class);
    }

    protected function pricing(): PricingService
    {
        return self::getContainer()->get(PricingService::class);
    }

    protected function orders(): OrderService
    {
        return self::getContainer()->get(OrderService::class);
    }

    protected function workflow(): OrderItemWorkflow
    {
        return self::getContainer()->get(OrderItemWorkflow::class);
    }

    protected function balance(int $ingredientId): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredientId]);
    }

    protected function reserved(int $ingredientId): string
    {
        return $this->db()->fetchOne('SELECT reserved_quantity FROM ingredient WHERE id = ?', [$ingredientId]);
    }

    protected function assertLedgerAndReservations(): void
    {
        self::assertSame([], $this->db()->fetchAllAssociative('SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0) OR i.reserved_quantity < 0 OR i.stock_quantity < i.reserved_quantity'));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i WHERE i.reserved_quantity <> coalesce((
                SELECT sum(oi.quantity) FROM order_ingredient oi JOIN order_item item ON item.id = oi.order_item_id
                WHERE oi.ingredient_id = i.id AND item.status IN ('PENDING', 'PREPARING', 'READY')
            ), 0)
            SQL));
        self::assertSame([], $this->db()->fetchAllAssociative('SELECT order_ingredient_id FROM stock_movement WHERE order_ingredient_id IS NOT NULL GROUP BY order_ingredient_id HAVING count(*) > 1'));
    }
}
