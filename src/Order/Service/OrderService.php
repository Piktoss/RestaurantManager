<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Menu;
use App\Menu\Repository\MenuRepository;
use App\Menu\Service\MenuService;
use App\Order\DTO\OrderedMenuReceipt;
use App\Order\DTO\OrderItemReceipt;
use App\Order\DTO\OrderReceipt;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderedMenu;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Order\Repository\OrderRepository;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Service\StockService;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class OrderService
{
    public function __construct(
        private EntityManagerInterface $em,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private OrderRepository $orders,
        private MenuRepository $recipes,
        private StockService $stock,
        private ClockInterface $clock,
    ) {
    }

    public function open(User $actor, int $tableId): OrderReceipt
    {
        return $this->transactions->run($actor, Capability::Orders, function (User $fresh) use ($tableId): OrderReceipt {
            $table = $this->locks->get(RestaurantTable::class, $tableId);
            if (!$table->isActive || $this->orders->tableHasOpenOrder($tableId)) {
                throw new BusinessRuleViolation('An active table without an open order is required.');
            }
            $order = new CustomerOrder('ORD-'.bin2hex(random_bytes(12)), $table, $fresh, OrderStatus::Confirmed, $this->clock->now()->setTimezone(new DateTimeZone('UTC')));
            $this->em->persist($order);
            $this->em->flush();

            return OrderReceipt::from($order);
        });
    }

    public function addDish(User $actor, int $orderId, int $dishId, int $quantity = 1, ?string $notes = null): OrderItemReceipt
    {
        return $this->transactions->run($actor, Capability::Orders, function () use ($orderId, $dishId, $quantity, $notes): OrderItemReceipt {
            $order = $this->locks->get(CustomerOrder::class, $orderId);
            self::assertOpen($order);
            $dish = $this->locks->get(Dish::class, $dishId);
            $requirements = OrderDemand::forPortions($this->recipe($dish), $quantity);
            $ingredients = $this->validateDemand($requirements);
            $item = $this->newItem($order, $dish, $quantity, $dish->sellingPrice, $requirements, $ingredients, null, $notes);
            $order->status = OrderStatus::Confirmed;
            $this->stock->reserve($item->getIngredients()->toArray());

            return OrderItemReceipt::from($item);
        });
    }

    /** @param list<int> $selectedDishIds @return list<OrderedMenuReceipt> */
    public function addMenu(User $actor, int $orderId, int $menuId, array $selectedDishIds, int $quantity = 1): array
    {
        return $this->transactions->run($actor, Capability::Orders, function () use ($orderId, $menuId, $selectedDishIds, $quantity): array {
            if ($quantity < 1 || $quantity > 1000) {
                throw new \InvalidArgumentException('Add between 1 and 1000 purchased menu groups per operation.');
            }
            $order = $this->locks->get(CustomerOrder::class, $orderId);
            self::assertOpen($order);
            $menu = $this->locks->get(Menu::class, $menuId);
            if (!$menu->isActive) {
                throw new BusinessRuleViolation('An active menu is required.');
            }
            $selection = MenuService::validateSelection($this->recipes->menuOptionCategories($menuId), $selectedDishIds);
            $dishes = $needs = $weights = [];
            foreach ($selection as $category => $id) {
                $dishes[$category] = $this->locks->get(Dish::class, $id);
                $needs[$category] = $this->recipe($dishes[$category]);
                $weights[$category] = $dishes[$category]->sellingPrice;
            }
            $demand = OrderDemand::forPortions(OrderDemand::aggregate(array_values($needs)), $quantity);
            $ingredients = $this->validateDemand($demand);
            $allocation = MenuPriceAllocator::allocate($menu->sellingPrice, $weights);
            $groups = [];
            $allRequirements = [];
            for ($i = 0; $i < $quantity; ++$i) {
                $group = new OrderedMenu($order, $menu, $menu->name, $menu->sellingPrice);
                $this->em->persist($group);
                $children = [];
                foreach ($selection as $category => $dishId) {
                    $item = $this->newItem($order, $dishes[$category], 1, $allocation[$category], $needs[$category], $ingredients, $group);
                    $children[] = $item;
                    array_push($allRequirements, ...$item->getIngredients()->toArray());
                }
                $groups[] = [$group, $children];
            }
            $order->status = OrderStatus::Confirmed;
            // Persist all children before one aggregate reservation; no partial menu.
            $this->stock->reserve($allRequirements);

            return array_map(static fn (array $group): OrderedMenuReceipt => OrderedMenuReceipt::from($group[0], $group[1]), $groups);
        });
    }

    public function close(User $actor, int $orderId): OrderReceipt
    {
        return $this->transactions->run($actor, Capability::Orders, function () use ($orderId): OrderReceipt {
            $order = $this->locks->get(CustomerOrder::class, $orderId);
            self::assertOpen($order);
            $served = 0;
            foreach ($this->orders->items($orderId) as $item) {
                if (!in_array($item->status, [OrderItemStatus::Served, OrderItemStatus::Cancelled], true)) {
                    throw new BusinessRuleViolation('Every item must be served or cancelled before closure.');
                }
                $served += (int) ($item->status === OrderItemStatus::Served);
            }
            if ($served === 0) {
                throw new BusinessRuleViolation('An empty or all-cancelled order must be cancelled, not billed.');
            }
            $this->assertGroups($orderId);
            $this->stock->assertReservationLedger($this->orders->ingredientIds($orderId));
            if (!$this->orders->servedLedgerComplete($orderId)) {
                throw new BusinessRuleViolation('Served consumption snapshots are incomplete.');
            }
            $order->status = OrderStatus::Closed;
            $order->closedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return OrderReceipt::from($order);
        });
    }

    public function cancel(User $actor, int $orderId): OrderReceipt
    {
        return $this->transactions->run($actor, Capability::Orders, function () use ($orderId): OrderReceipt {
            $order = $this->locks->get(CustomerOrder::class, $orderId);
            self::assertOpen($order);
            foreach ($this->orders->items($orderId) as $item) {
                if ($item->status !== OrderItemStatus::Cancelled) {
                    throw new BusinessRuleViolation('Cancel all outstanding items or menus before cancelling the order.');
                }
            }
            $this->assertGroups($orderId);
            $this->stock->assertReservationLedger($this->orders->ingredientIds($orderId));
            $order->status = OrderStatus::Cancelled;
            $order->closedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return OrderReceipt::from($order);
        });
    }

    public static function assertOpen(CustomerOrder $order): void
    {
        if (!in_array($order->status, [OrderStatus::Draft, OrderStatus::Confirmed], true)) {
            throw new BusinessRuleViolation('A closed or cancelled order is immutable.');
        }
    }

    private function recipe(Dish $dish): array
    {
        if (!$dish->isActive || trim($dish->recipe ?? '') === '') {
            throw new BusinessRuleViolation('An active dish with recipe instructions is required.');
        }
        $needs = [];
        foreach ($this->recipes->dishLines($dish->getId()) as $line) {
            $needs[$line->ingredient->getId()] = Decimal::quantity($line->quantity);
        }
        if ($needs === []) {
            throw new BusinessRuleViolation('A dish without direct ingredients cannot be ordered.');
        }

        return $needs;
    }

    private function validateDemand(array $demand): array
    {
        $ingredients = $this->locks->ingredients(array_keys($demand));
        $this->stock->assertAvailable($demand, $ingredients);
        foreach ($ingredients as $ingredient) {
            if (!$this->stock->knownValuation($ingredient)) {
                throw new BusinessRuleViolation('Resolve unknown stock valuation before confirming an order.');
            }
        }

        return $ingredients;
    }

    private function newItem(CustomerOrder $order, Dish $dish, int $quantity, string $price, array $requirements, array $ingredients, ?OrderedMenu $group = null, ?string $notes = null): OrderItem
    {
        $item = new OrderItem($order, $dish, $dish->name, $quantity, Decimal::money($price), '0.00000000', OrderItemStatus::Pending,
            orderedMenu: $group, notes: $notes, createdAt: $this->clock->now()->setTimezone(new DateTimeZone('UTC')));
        $this->em->persist($item);
        foreach ($requirements as $id => $needed) {
            $this->em->persist(new OrderIngredient($item, $ingredients[$id], $needed, '0.00000000'));
        }

        return $item;
    }

    private function assertGroups(int $orderId): void
    {
        foreach ($this->orders->menus($orderId) as $group) {
            $items = $this->orders->menuItems($group->getId());
            $statuses = array_unique(array_map(static fn (OrderItem $item): string => $item->status->value, $items));
            if (count($items) !== 3 || count($statuses) !== 1
                || !in_array(reset($statuses), [OrderItemStatus::Served->value, OrderItemStatus::Cancelled->value], true)) {
                throw new BusinessRuleViolation('Every purchased menu must be entirely fulfilled or entirely cancelled.');
            }
        }
    }
}
