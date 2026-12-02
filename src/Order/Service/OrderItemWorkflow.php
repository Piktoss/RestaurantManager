<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Auth\Entity\User;
use App\Auth\Security\BusinessPolicy;
use App\Order\DTO\OrderedMenuReceipt;
use App\Order\DTO\OrderItemReceipt;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderedMenu;
use App\Order\Entity\OrderItem;
use App\Order\Enum\OrderItemStatus;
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

final readonly class OrderItemWorkflow
{
    public function __construct(
        private EntityManagerInterface $em,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private OrderRepository $orders,
        private StockService $stock,
        private BusinessPolicy $policy,
        private ClockInterface $clock,
    ) {
    }

    public function start(User $actor, int $itemId): OrderItemReceipt
    {
        return $this->advance($actor, $itemId, OrderItemStatus::Preparing);
    }

    public function ready(User $actor, int $itemId): OrderItemReceipt
    {
        return $this->advance($actor, $itemId, OrderItemStatus::Ready);
    }

    public function serve(User $actor, int $itemId): OrderItemReceipt
    {
        return $this->transactions->run($actor, Capability::Serve, function () use ($itemId): OrderItemReceipt {
            $item = $this->item($itemId);
            ItemTransitionPolicy::assertTransition($item->status, OrderItemStatus::Served);
            $total = $this->stock->consume($this->orders->requirements($itemId));
            $item->unitCost = Decimal::cost(Decimal::div($total, (string) $item->quantity));
            $item->status = OrderItemStatus::Served;
            $item->servedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $this->em->flush();

            return OrderItemReceipt::from($item);
        });
    }

    public function cancelItem(User $actor, int $itemId, ?bool $inputsUsed = null, ?string $reason = null): OrderItemReceipt
    {
        $capability = $inputsUsed === null ? Capability::Orders : Capability::Kitchen;

        return $this->transactions->run($actor, $capability, function (User $fresh) use ($itemId, $inputsUsed, $reason): OrderItemReceipt {
            $item = $this->item($itemId);
            if ($item->orderedMenu !== null) {
                throw new BusinessRuleViolation('A composed menu must be cancelled as an entire group.');
            }
            ItemTransitionPolicy::assertTransition($item->status, OrderItemStatus::Cancelled);
            $this->policy->denyUnlessAllowed($fresh, $item->status === OrderItemStatus::Pending ? Capability::Orders : Capability::Kitchen);
            $used = ItemTransitionPolicy::inputsUsed($item->status, $inputsUsed);
            $this->cancel($item, $used, $reason);

            return OrderItemReceipt::from($item);
        });
    }

    /** @param array<int, bool> $inputsUsedByItem Kitchen decisions for preparing/ready children. */
    public function cancelMenu(User $actor, int $orderedMenuId, array $inputsUsedByItem = [], ?string $reason = null): OrderedMenuReceipt
    {
        $capability = $inputsUsedByItem === [] ? Capability::Orders : Capability::Kitchen;

        return $this->transactions->run($actor, $capability, function (User $fresh) use ($orderedMenuId, $inputsUsedByItem, $reason): OrderedMenuReceipt {
            $order = $this->locks->get(CustomerOrder::class, $this->orders->orderIdForMenu($orderedMenuId));
            OrderService::assertOpen($order);
            $group = $this->locks->get(OrderedMenu::class, $orderedMenuId);
            $items = $this->orders->menuItems($orderedMenuId);
            if (count($items) !== 3) {
                throw new BusinessRuleViolation('A composed menu must contain three children.');
            }
            $decisions = [];
            $hasPreparation = false;
            foreach ($items as $item) {
                if ($item->status === OrderItemStatus::Served) {
                    throw new BusinessRuleViolation('A menu with a served child must be fulfilled; partial refunds are unsupported.');
                }
                $hasPreparation = $hasPreparation || in_array($item->status, [OrderItemStatus::Preparing, OrderItemStatus::Ready], true);
                $value = $inputsUsedByItem[$item->getId()] ?? null;
                if ($value !== null && !is_bool($value)) {
                    throw new BusinessRuleViolation('Kitchen usage decisions must be boolean.');
                }
                $decisions[$item->getId()] = ItemTransitionPolicy::inputsUsed($item->status, $value);
            }
            if (array_diff(array_keys($inputsUsedByItem), array_keys($decisions)) !== []) {
                throw new BusinessRuleViolation('A kitchen decision refers to an item outside this menu.');
            }
            $this->policy->denyUnlessAllowed($fresh, $hasPreparation ? Capability::Kitchen : Capability::Orders);
            foreach ($items as $item) {
                $this->cancel($item, $decisions[$item->getId()], $reason);
            }

            return OrderedMenuReceipt::from($group, $items);
        });
    }

    private function advance(User $actor, int $itemId, OrderItemStatus $next): OrderItemReceipt
    {
        return $this->transactions->run($actor, Capability::Kitchen, function () use ($itemId, $next): OrderItemReceipt {
            $item = $this->item($itemId);
            ItemTransitionPolicy::assertTransition($item->status, $next);
            $item->status = $next;

            return OrderItemReceipt::from($item);
        });
    }

    private function item(int $id): OrderItem
    {
        $order = $this->locks->get(CustomerOrder::class, $this->orders->orderIdForItem($id));
        OrderService::assertOpen($order);

        return $this->locks->get(OrderItem::class, $id);
    }

    private function cancel(OrderItem $item, bool $used, ?string $reason): void
    {
        $requirements = $this->orders->requirements($item->getId());
        if ($used) {
            $total = $this->stock->consume($requirements, true, $reason);
            $item->unitCost = Decimal::cost(Decimal::div($total, (string) $item->quantity));
        } else {
            $this->stock->release($requirements);
        }
        $item->status = OrderItemStatus::Cancelled;
        if ($reason !== null && trim($reason) !== '') {
            $item->notes = trim(($item->notes ?? '')."\nCancellation: ".trim($reason));
        }
        // Ownership SQL for the next menu child must see this terminal status.
        $this->em->flush();
    }
}
