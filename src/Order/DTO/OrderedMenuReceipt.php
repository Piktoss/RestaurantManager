<?php

declare(strict_types=1);

namespace App\Order\DTO;

use App\Order\Entity\OrderedMenu;

final readonly class OrderedMenuReceipt
{
    /** @param list<OrderItemReceipt> $items */
    public function __construct(public int $orderedMenuId, public int $orderId, public string $menuName, public string $sellingPrice, public array $items)
    {
    }

    public static function from(OrderedMenu $menu, array $items): self
    {
        return new self($menu->getId(), $menu->order->getId(), $menu->menuNameSnapshot, $menu->sellingPrice, array_map(OrderItemReceipt::from(...), $items));
    }
}
