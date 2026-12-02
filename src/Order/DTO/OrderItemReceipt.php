<?php

declare(strict_types=1);

namespace App\Order\DTO;

use App\Order\Entity\OrderItem;
use App\Order\Enum\OrderItemStatus;
use DateTimeImmutable;

/** No actual costs, margins or entity references are exposed to kitchen/waiter callers. */
final readonly class OrderItemReceipt
{
    public function __construct(public int $itemId, public int $orderId, public string $dishName, public int $quantity, public string $unitPrice, public OrderItemStatus $status, public ?int $orderedMenuId, public ?DateTimeImmutable $servedAt)
    {
    }

    public static function from(OrderItem $item): self
    {
        return new self($item->getId(), $item->order->getId(), $item->dishNameSnapshot, $item->quantity, $item->unitPrice, $item->status, $item->orderedMenu?->getId(), $item->servedAt);
    }
}
