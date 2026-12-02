<?php

declare(strict_types=1);

namespace App\Order\DTO;

use App\Order\Entity\CustomerOrder;
use App\Order\Enum\OrderStatus;
use DateTimeImmutable;

final readonly class OrderReceipt
{
    public function __construct(public int $orderId, public string $reference, public int $tableNumber, public OrderStatus $status, public DateTimeImmutable $createdAt, public ?DateTimeImmutable $closedAt)
    {
    }

    public static function from(CustomerOrder $order): self
    {
        return new self($order->getId(), $order->reference, $order->table->number, $order->status, $order->createdAt, $order->closedAt);
    }
}
