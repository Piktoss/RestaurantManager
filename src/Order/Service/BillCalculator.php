<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Auth\Entity\User;
use App\Order\DTO\BillLine;
use App\Order\DTO\BillSelection;
use App\Order\DTO\CustomerBill;
use App\Order\DTO\FinancialBill;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderItem;
use App\Order\Enum\BillLineType;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Order\Repository\OrderRepository;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;

final readonly class BillCalculator
{
    public function __construct(private BusinessTransaction $transactions, private EntityLock $locks, private OrderRepository $orders)
    {
    }

    public function customer(User $actor, int $orderId): CustomerBill
    {
        return $this->transactions->run($actor, Capability::ViewBill, fn (): CustomerBill => $this->closedBill($orderId));
    }

    public function financial(User $actor, int $orderId): FinancialBill
    {
        return $this->transactions->run($actor, Capability::Financial, function () use ($orderId): FinancialBill {
            $bill = $this->closedBill($orderId);
            $exactCost = Decimal::nonNegative($this->orders->actualSoldCost($orderId));
            $totals = BillMath::financialTotals($bill->revenue, $exactCost);

            return new FinancialBill($bill, $totals['soldFoodCost'], $totals['grossFoodMargin'], $totals['grossFoodMarginPercent'], $exactCost);
        });
    }

    private function closedBill(int $id): CustomerBill
    {
        $order = $this->locks->get(CustomerOrder::class, $id);
        if ($order->status !== OrderStatus::Closed || $order->closedAt === null) {
            throw new BusinessRuleViolation('Finalized bills are available only for closed orders.');
        }
        $lines = [];
        foreach ($this->orders->items($id) as $item) {
            if (!in_array($item->status, [OrderItemStatus::Served, OrderItemStatus::Cancelled], true)) {
                throw new BusinessRuleViolation('A finalized bill cannot contain outstanding items.');
            }
            if ($item->status === OrderItemStatus::Served && $item->orderedMenu === null) {
                $lines[] = new BillLine($item->getId(), BillLineType::Dish, $item->dishNameSnapshot, $item->quantity, $item->unitPrice);
            }
        }
        foreach ($this->orders->menus($id) as $menu) {
            $items = $this->orders->menuItems($menu->getId());
            if (count($items) !== 3) {
                throw new BusinessRuleViolation('A purchased menu must have its three historical selections.');
            }
            $statuses = array_unique(array_map(static fn (OrderItem $item): string => $item->status->value, $items));
            if (count($statuses) !== 1 || !in_array(reset($statuses), [OrderItemStatus::Served->value, OrderItemStatus::Cancelled->value], true)) {
                throw new BusinessRuleViolation('A purchased menu must be entirely fulfilled or entirely cancelled.');
            }
            if (reset($statuses) === OrderItemStatus::Cancelled->value) {
                continue;
            }
            foreach ($items as $item) {
                if ($item->quantity !== 1 || $item->order->getId() !== $id) {
                    throw new BusinessRuleViolation('Menu child snapshots do not match their commercial group.');
                }
            }
            $selections = array_map(static fn (OrderItem $item): BillSelection => new BillSelection($item->dishNameSnapshot, $item->quantity), $items);
            $lines[] = new BillLine($menu->getId(), BillLineType::Menu, $menu->menuNameSnapshot, 1, $menu->sellingPrice, $selections);
        }
        if ($lines === [] || !$this->orders->servedLedgerComplete($id)) {
            throw new BusinessRuleViolation('A finalized bill needs billable items and complete actual consumption snapshots.');
        }

        return new CustomerBill($id, $order->reference, $order->table->number, $order->createdAt, $order->closedAt, $lines, BillMath::revenue($lines));
    }
}
