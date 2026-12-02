<?php

declare(strict_types=1);

namespace App\Tests\Order\Integration;

use App\Auth\Enum\UserRole;
use App\Menu\Entity\Dish;
use App\Menu\Service\MenuService;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderedMenu;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Shared\Exception\BusinessRuleViolation;
use App\Tests\Order\Support\OrderTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class OrderManagementTest extends OrderTestCase
{
    public function testWaiterOpensOneSessionPerActiveTableWithUniqueReferenceAndSafeReceipt(): void
    {
        $waiter = $this->staff(UserRole::Waiter);
        $table = $this->table();
        $order = $this->orders()->open($waiter, $table->getId());
        self::assertSame($table->number, $order->tableNumber);
        self::assertSame(OrderStatus::Confirmed, $order->status);
        self::assertNotSame('', $order->reference);
        self::assertFalse(property_exists($order, 'waiter'));
        self::assertFalse(property_exists($order, 'cost'));
        $other = $this->orders()->open($waiter, $this->table()->getId());
        self::assertNotSame($order->reference, $other->reference);
        try {
            $this->orders()->open($waiter, $table->getId());
            self::fail('Only one open order may occupy a table.');
        } catch (BusinessRuleViolation) {
            self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM customer_order WHERE table_id = ? AND status IN ('DRAFT', 'CONFIRMED')", [$table->getId()]));
        }
    }

    public function testInactiveTableCannotBeOpened(): void
    {
        $manager = $this->staff();
        $this->expectException(BusinessRuleViolation::class);
        $this->orders()->open($manager, $this->table(false)->getId());
    }

    public function testStandaloneItemReservesTotalRequirementsAndSnapshotsAtConfirmation(): void
    {
        $manager = $this->staff();
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $item = $this->orders()->addDish($waiter, $order->orderId, $dish->getId(), 2, 'Sans sel.');
        self::assertSame(OrderItemStatus::Pending, $item->status);
        self::assertSame(2, $item->quantity);
        self::assertSame('65.00', $item->unitPrice);
        self::assertNull($item->orderedMenuId);
        self::assertFalse(property_exists($item, 'unitCost'));
        self::assertSame('20.000', $this->reserved($raw->getId()));
        self::assertSame('1000.000', $this->balance($raw->getId()));
        self::assertSame(['quantity' => '20.000', 'unit_cost_snapshot' => '0.00000000'], $this->db()->fetchAssociative('SELECT quantity, unit_cost_snapshot FROM order_ingredient WHERE order_item_id = ?', [$item->itemId]));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        $this->assertLedgerAndReservations();
    }

    public function testRecipeAndPriceEditsCannotRewriteExistingRequirementsOrApprovedOrderPrice(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $old = $this->orders()->addDish($waiter, $order->orderId, $dish->getId(), 2);
        $this->recipes()->setDishRecipe($manager, $dish->getId(), 'New recipe.', [$raw->getId() => '30']);
        $this->pricing()->setManualPrice($manager, $dish->getId(), '99');
        $new = $this->orders()->addDish($waiter, $order->orderId, $dish->getId());
        self::assertSame('99.00', $new->unitPrice);
        self::assertSame('50.000', $this->reserved($raw->getId()));
        $this->fulfill($chef, $waiter, $old->itemId);
        self::assertSame('980.000', $this->balance($raw->getId()));
        self::assertSame('30.000', $this->reserved($raw->getId()));
        self::assertSame(['unit_price' => '65.00', 'unit_cost' => '0.10000000'], $this->db()->fetchAssociative('SELECT unit_price, unit_cost FROM order_item WHERE id = ?', [$old->itemId]));
        self::assertSame('20.000', $this->db()->fetchOne('SELECT quantity FROM order_ingredient WHERE order_item_id = ?', [$old->itemId]));
        self::assertSame('-20.000', $this->db()->fetchOne('SELECT m.quantity FROM stock_movement m JOIN order_ingredient oi ON oi.id = m.order_ingredient_id WHERE oi.order_item_id = ?', [$old->itemId]));
        $this->assertLedgerAndReservations();
    }

    public function testComposedMenusCreateSeparateGroupsThreeChildrenAndOneAllocatedPricePerGroup(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        $groups = $this->orders()->addMenu($manager, $order->orderId, $menu['menuId'], $menu['dishIds'], 2);
        self::assertCount(2, $groups);
        self::assertNotSame($groups[0]->orderedMenuId, $groups[1]->orderedMenuId);
        foreach ($groups as $group) {
            self::assertSame('150.00', $group->sellingPrice);
            self::assertCount(3, $group->items);
            self::assertSame(['1', '1', '1'], array_map('strval', array_column($group->items, 'quantity')));
            self::assertSame('150.00', $this->db()->fetchOne('SELECT sum(unit_price)::numeric(20,2)::text FROM order_item WHERE ordered_menu_id = ?', [$group->orderedMenuId]));
            self::assertFalse(property_exists($group, 'foodCost'));
        }
        self::assertSame('60.000', $this->reserved($raw->getId()));
        self::assertSame(6, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item WHERE order_id = ?', [$order->orderId]));
        $this->assertLedgerAndReservations();
    }

    public function testInsufficientCombinedMenuDemandRejectsEveryGroupAndReservation(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager, '25', '1');
        $menu = $this->menu($manager, $raw->getId(), '10');
        $order = $this->orders()->open($manager, $this->table()->getId());
        try {
            $this->orders()->addMenu($manager, $order->orderId, $menu['menuId'], $menu['dishIds']);
            self::fail('Three individually available dishes still need their combined stock.');
        } catch (BusinessRuleViolation) {
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM ordered_menu'));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item'));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_ingredient'));
            self::assertSame('0.000', $this->reserved($raw->getId()));
            self::assertSame('25.000', $this->balance($raw->getId()));
        }
    }

    public function testInactiveDishOrMenuCannotBeConfirmed(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        $this->recipes()->setDishActive($manager, $menu['dishIds'][0], false);
        foreach (['dish', 'selection', 'menu'] as $operation) {
            if ($operation === 'menu') {
                self::getContainer()->get(MenuService::class)->setActive($manager, $menu['menuId'], false);
            }
            try {
                $operation === 'dish'
                    ? $this->orders()->addDish($manager, $order->orderId, $menu['dishIds'][0])
                    : $this->orders()->addMenu($manager, $order->orderId, $menu['menuId'], $menu['dishIds']);
                self::fail('Inactive commercial offerings cannot be confirmed.');
            } catch (BusinessRuleViolation) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item'));
                self::assertSame('0.000', $this->reserved($raw->getId()));
            }
        }
    }

    public function testMenuSelectionsMustBelongToThatMenuAndHaveOneOfEachCategory(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $outsider = $this->dish($manager, $raw->getId(), category: 'STARTER', name: 'Not a menu option');
        $order = $this->orders()->open($manager, $this->table()->getId());
        foreach ([[$menu['dishIds'][0], $menu['dishIds'][1]], [$outsider->getId(), $menu['dishIds'][1], $menu['dishIds'][2]], [$menu['dishIds'][0], $menu['dishIds'][0], $menu['dishIds'][2]]] as $selection) {
            try {
                $this->orders()->addMenu($manager, $order->orderId, $menu['menuId'], $selection);
                self::fail('Menu selections are validated before creating any children.');
            } catch (BusinessRuleViolation) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM ordered_menu'));
                self::assertSame('0.000', $this->reserved($raw->getId()));
            }
        }
    }

    public function testCachedAvailabilityCannotAuthorizeOversellingOrHideAuthoritativeStock(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager, '10', '1');
        $dish = $this->dish($manager, $raw->getId(), '10');
        $order = $this->orders()->open($manager, $this->table()->getId());
        $this->db()->executeStatement('UPDATE dish SET is_available = false WHERE id = ?', [$dish->getId()]);
        $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        $this->db()->executeStatement('UPDATE dish SET is_available = true WHERE id = ?', [$dish->getId()]);
        try {
            $this->orders()->addDish($manager, $order->orderId, $dish->getId());
            self::fail('A stale availability flag cannot replace locked stock validation.');
        } catch (BusinessRuleViolation) {
            self::assertSame('10.000', $this->reserved($raw->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item'));
        }
    }

    #[DataProvider('invalidQuantities')]
    public function testConfirmedItemQuantitiesMustBePositive(int $quantity): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        try {
            $this->orders()->addDish($manager, $order->orderId, $dish->getId(), $quantity);
            self::fail('Confirmed quantities must be positive.');
        } catch (BusinessRuleViolation|\InvalidArgumentException) {
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM order_item'));
        }
    }

    public static function invalidQuantities(): iterable
    {
        yield [0];
        yield [-1];
    }

    public function testKitchenTransitionsAndServingEnforceRolesAndCannotSkipOrReplay(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $item = $this->orders()->addDish($waiter, $order->orderId, $dish->getId());
        foreach (['skip', 'waiter-start', 'chef-serve'] as $operation) {
            try {
                match ($operation) {
                    'skip' => $this->workflow()->serve($waiter, $item->itemId),
                    'waiter-start' => $this->workflow()->start($waiter, $item->itemId),
                    'chef-serve' => $this->workflow()->serve($chef, $item->itemId),
                };
                self::fail('Invalid workflow or actor must be rejected.');
            } catch (BusinessRuleViolation|AccessDeniedException) {
                self::assertSame('10.000', $this->reserved($raw->getId()));
                self::assertSame('1000.000', $this->balance($raw->getId()));
            }
        }
        self::assertSame(OrderItemStatus::Preparing, $this->workflow()->start($chef, $item->itemId)->status);
        self::assertSame(OrderItemStatus::Ready, $this->workflow()->ready($chef, $item->itemId)->status);
        $served = $this->workflow()->serve($waiter, $item->itemId);
        self::assertSame(OrderItemStatus::Served, $served->status);
        self::assertNotNull($served->servedAt);
        self::assertFalse(property_exists($served, 'unitCost'));
        self::assertSame('990.000', $this->balance($raw->getId()));
        self::assertSame('0.000', $this->reserved($raw->getId()));
        try {
            $this->workflow()->serve($waiter, $item->itemId);
            self::fail('A replayed serving cannot deduct twice.');
        } catch (BusinessRuleViolation) {
            self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'SERVING'"));
        }
        $this->assertLedgerAndReservations();
    }

    public function testPendingCancellationReleasesOnlyItsOwnReservationWithoutPhysicalMovement(): void
    {
        $manager = $this->staff();
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $first = $this->orders()->addDish($waiter, $order->orderId, $dish->getId());
        $second = $this->orders()->addDish($waiter, $order->orderId, $dish->getId(), 2);
        self::assertSame(OrderItemStatus::Cancelled, $this->workflow()->cancelItem($waiter, $first->itemId)->status);
        self::assertSame('20.000', $this->reserved($raw->getId()));
        self::assertSame('1000.000', $this->balance($raw->getId()));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        self::assertSame('PENDING', $this->db()->fetchOne('SELECT status FROM order_item WHERE id = ?', [$second->itemId]));
        $this->expectException(BusinessRuleViolation::class);
        $this->workflow()->cancelItem($waiter, $first->itemId);
    }

    #[DataProvider('usedInputDecisions')]
    public function testPreparationCancellationRequiresTrustedDecisionAndWasteWhenInputsUsed(bool $used): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $item = $this->orders()->addDish($waiter, $order->orderId, $dish->getId(), 2);
        $this->workflow()->start($chef, $item->itemId);
        try {
            $this->workflow()->cancelItem($manager, $item->itemId);
            self::fail('Preparation cannot be cancelled without an explicit input-use decision.');
        } catch (BusinessRuleViolation) {
            self::assertSame('20.000', $this->reserved($raw->getId()));
        }
        try {
            $this->workflow()->cancelItem($waiter, $item->itemId, $used, 'Waiter cannot decide.');
            self::fail('Only chef or manager can decide whether prepared inputs were used.');
        } catch (AccessDeniedException) {
            self::assertSame('20.000', $this->reserved($raw->getId()));
        }
        $cancelled = $this->workflow()->cancelItem($chef, $item->itemId, $used, $used ? 'Preparation already used the inputs.' : null);
        self::assertSame(OrderItemStatus::Cancelled, $cancelled->status);
        self::assertSame('0.000', $this->reserved($raw->getId()));
        self::assertSame($used ? '980.000' : '1000.000', $this->balance($raw->getId()));
        self::assertSame($used ? 1 : 0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'WASTE'"));
        self::assertSame(0, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'SERVING'"));
        $this->assertLedgerAndReservations();
    }

    public static function usedInputDecisions(): iterable
    {
        yield [false];
        yield [true];
    }

    public function testMenuChildrenCannotBeCancelledIndependentlyAndWholeCancellationIsAtomic(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $group = $this->orders()->addMenu($waiter, $order->orderId, $menu['menuId'], $menu['dishIds'])[0];
        $first = $group->items[0];
        try {
            $this->workflow()->cancelItem($waiter, $first->itemId);
            self::fail('A fixed-price menu child cannot be independently cancelled.');
        } catch (BusinessRuleViolation) {
            self::assertSame('30.000', $this->reserved($raw->getId()));
        }
        $this->workflow()->start($chef, $first->itemId);
        try {
            $this->workflow()->cancelMenu($manager, $group->orderedMenuId);
            self::fail('The preparing child requires an explicit input-use decision.');
        } catch (BusinessRuleViolation) {
            self::assertSame('30.000', $this->reserved($raw->getId()));
        }
        $cancelled = $this->workflow()->cancelMenu($chef, $group->orderedMenuId, [$first->itemId => true], 'Menu preparation abandoned.');
        foreach ($cancelled->items as $item) {
            self::assertSame(OrderItemStatus::Cancelled, $item->status);
        }
        self::assertSame('990.000', $this->balance($raw->getId()));
        self::assertSame('0.000', $this->reserved($raw->getId()));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'WASTE'"));
        self::assertSame(OrderStatus::Cancelled, $this->orders()->cancel($waiter, $order->orderId)->status);
        $this->assertLedgerAndReservations();
    }

    public function testServedMenuComponentRequiresRemainingChildrenToBeFulfilled(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($waiter, $this->table()->getId());
        $group = $this->orders()->addMenu($waiter, $order->orderId, $menu['menuId'], $menu['dishIds'])[0];
        $this->fulfill($chef, $waiter, $group->items[0]->itemId);
        try {
            $this->workflow()->cancelMenu($manager, $group->orderedMenuId);
            self::fail('A menu cannot be partially refunded after serving one included dish.');
        } catch (BusinessRuleViolation) {
            self::assertSame('20.000', $this->reserved($raw->getId()));
        }
        $this->fulfill($chef, $waiter, $group->items[1]->itemId);
        $this->fulfill($chef, $waiter, $group->items[2]->itemId);
        self::assertSame(OrderStatus::Closed, $this->orders()->close($waiter, $order->orderId)->status);
        self::assertSame('970.000', $this->balance($raw->getId()));
        $this->assertLedgerAndReservations();
    }

    public function testClosingRequiresServedBillableItemsAndPreservesOtherOrdersReservations(): void
    {
        $manager = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $waiter = $this->staff(UserRole::Waiter);
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $first = $this->orders()->open($waiter, $this->table()->getId());
        try {
            $this->orders()->close($waiter, $first->orderId);
            self::fail('An empty order is cancelled rather than billed.');
        } catch (BusinessRuleViolation) {
            self::assertSame('CONFIRMED', $this->db()->fetchOne('SELECT status FROM customer_order WHERE id = ?', [$first->orderId]));
        }
        $item = $this->orders()->addDish($waiter, $first->orderId, $dish->getId());
        try {
            $this->orders()->close($waiter, $first->orderId);
            self::fail('Outstanding items must be served or cancelled.');
        } catch (BusinessRuleViolation) {
            self::assertSame('10.000', $this->reserved($raw->getId()));
        }
        $other = $this->orders()->open($waiter, $this->table()->getId());
        $this->orders()->addDish($waiter, $other->orderId, $dish->getId(), 2);
        $this->fulfill($chef, $waiter, $item->itemId);
        $closed = $this->orders()->close($waiter, $first->orderId);
        self::assertSame(OrderStatus::Closed, $closed->status);
        self::assertNotNull($closed->closedAt);
        self::assertSame('20.000', $this->reserved($raw->getId()));
        self::assertSame('CONFIRMED', $this->db()->fetchOne('SELECT status FROM customer_order WHERE id = ?', [$other->orderId]));
        $this->assertLedgerAndReservations();
    }

    public function testAllCancelledAndEmptyOrdersUseControlledCancellationAndFreeTheTable(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $table = $this->table();
        $empty = $this->orders()->open($manager, $table->getId());
        self::assertSame(OrderStatus::Cancelled, $this->orders()->cancel($manager, $empty->orderId)->status);
        $order = $this->orders()->open($manager, $table->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        try {
            $this->orders()->cancel($manager, $order->orderId);
            self::fail('Order cancellation cannot discard an outstanding kitchen item.');
        } catch (BusinessRuleViolation) {
            self::assertSame('10.000', $this->reserved($raw->getId()));
        }
        $this->workflow()->cancelItem($manager, $item->itemId);
        try {
            $this->orders()->close($manager, $order->orderId);
            self::fail('An all-cancelled order has no commercial bill.');
        } catch (BusinessRuleViolation) {
            self::assertSame(OrderStatus::Cancelled, $this->orders()->cancel($manager, $order->orderId)->status);
        }
        self::assertSame('0.000', $this->reserved($raw->getId()));
        $this->orders()->open($manager, $table->getId());
        self::assertSame(3, (int) $this->db()->fetchOne('SELECT count(*) FROM customer_order WHERE table_id = ?', [$table->getId()]));
    }

    #[DataProvider('confirmedSnapshotMutations')]
    public function testConfirmedQuantitiesPricesAndRequirementsCannotBeRewritten(string $field): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        $receipt = $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        $requirementId = (int) $this->db()->fetchOne('SELECT id FROM order_ingredient WHERE order_item_id = ?', [$receipt->itemId]);
        $this->em()->clear();
        if ($field === 'requirement') {
            $this->em()->find(OrderIngredient::class, $requirementId)->quantity = '999';
        } else {
            $item = $this->em()->find(OrderItem::class, $receipt->itemId);
            match ($field) {
                'quantity' => $item->quantity = 2,
                'price' => $item->unitPrice = '999',
                'name' => $item->dishNameSnapshot = 'Rewritten',
            };
        }
        $this->expectException(BusinessRuleViolation::class);
        $this->em()->flush();
    }

    public static function confirmedSnapshotMutations(): iterable
    {
        yield ['quantity'];
        yield ['price'];
        yield ['name'];
        yield ['requirement'];
    }

    #[DataProvider('closedHistoryMutations')]
    public function testClosedOrderAndLazyLoadedChildrenAreImmutable(string $mutation): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $menu = $this->menu($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        $group = $this->orders()->addMenu($manager, $order->orderId, $menu['menuId'], $menu['dishIds'])[0];
        foreach ($group->items as $item) {
            $this->fulfill($manager, $manager, $item->itemId);
        }
        $this->orders()->close($manager, $order->orderId);
        $itemId = $group->items[0]->itemId;
        $requirementId = (int) $this->db()->fetchOne('SELECT id FROM order_ingredient WHERE order_item_id = ?', [$itemId]);
        $this->em()->clear();
        if ($mutation === 'order-status') {
            $this->em()->find(CustomerOrder::class, $order->orderId)->status = OrderStatus::Confirmed;
        } elseif ($mutation === 'menu-price') {
            $this->em()->find(OrderedMenu::class, $group->orderedMenuId)->sellingPrice = '999';
        } elseif ($mutation === 'requirement-cost') {
            $this->em()->find(OrderIngredient::class, $requirementId)->unitCostSnapshot = '999';
        } else {
            $item = $this->em()->find(OrderItem::class, $itemId);
            if ($mutation === 'delete') {
                $this->em()->remove($item);
            } elseif ($mutation === 'item-status') {
                $item->status = OrderItemStatus::Ready;
            } else {
                $item->unitCost = '999';
            }
        }
        $this->expectException(BusinessRuleViolation::class);
        $this->em()->flush();
    }

    public static function closedHistoryMutations(): iterable
    {
        yield ['order-status'];
        yield ['menu-price'];
        yield ['requirement-cost'];
        yield ['item-status'];
        yield ['item-cost'];
        yield ['delete'];
    }

    public function testClosedOrderCannotAcceptNewItemsAndCannotBeCancelled(): void
    {
        $manager = $this->staff();
        $raw = $this->stockedIngredient($manager);
        $dish = $this->dish($manager, $raw->getId());
        $order = $this->orders()->open($manager, $this->table()->getId());
        $item = $this->orders()->addDish($manager, $order->orderId, $dish->getId());
        $this->fulfill($manager, $manager, $item->itemId);
        $this->orders()->close($manager, $order->orderId);
        foreach (['add', 'cancel', 'cancel-item'] as $operation) {
            try {
                match ($operation) {
                    'add' => $this->orders()->addDish($manager, $order->orderId, $dish->getId()),
                    'cancel' => $this->orders()->cancel($manager, $order->orderId),
                    'cancel-item' => $this->workflow()->cancelItem($manager, $item->itemId),
                };
                self::fail('A finalized bill cannot be mutated through a service entry point.');
            } catch (BusinessRuleViolation) {
                self::assertSame('CLOSED', $this->db()->fetchOne('SELECT status FROM customer_order WHERE id = ?', [$order->orderId]));
                self::assertSame('990.000', $this->balance($raw->getId()));
            }
        }
    }

    public function testChefCannotTakeOrdersOrCloseBills(): void
    {
        $chef = $this->staff(UserRole::Chef);
        foreach (['open', 'add', 'close'] as $operation) {
            try {
                match ($operation) {
                    'open' => $this->orders()->open($chef, 1),
                    'add' => $this->orders()->addDish($chef, 1, 1),
                    'close' => $this->orders()->close($chef, 1),
                };
                self::fail('Chef permission does not include waiter operations.');
            } catch (AccessDeniedException) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM customer_order'));
            }
        }
    }
}
