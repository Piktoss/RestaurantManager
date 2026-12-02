<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Order\DTO\BillLine;
use App\Order\DTO\BillSelection;
use App\Order\Enum\BillLineType;
use App\Order\Repository\OperationsViewRepository;

/** Open-order commercial projection uses existing bill value objects and arithmetic. */
final readonly class OrderView
{
    public function __construct(private OperationsViewRepository $orders)
    {
    }

    public function read(int $id): array
    {
        $order = $this->orders->order($id);
        $items = $this->orders->items($id);
        $groups = [];
        $commercial = [];
        foreach ($items as $item) {
            if ($item['ordered_menu_id'] === null) {
                if ($item['status'] !== 'CANCELLED') {
                    $commercial[] = new BillLine((int) $item['id'], BillLineType::Dish, $item['name'], (int) $item['quantity'], $item['unit_price']);
                }
            } else {
                $groups[$item['ordered_menu_id']][] = $item;
            }
        }
        $menus = $this->orders->orderedMenus($id);
        foreach ($menus as &$menu) {
            $menu['items'] = $groups[$menu['id']] ?? [];
            $menu['cancelled'] = $menu['items'] !== [] && count(array_filter($menu['items'], static fn (array $item): bool => $item['status'] !== 'CANCELLED')) === 0;
            $menu['served'] = count(array_filter($menu['items'], static fn (array $item): bool => $item['status'] === 'SERVED')) > 0;
            $menu['pending'] = count(array_filter($menu['items'], static fn (array $item): bool => $item['status'] !== 'PENDING')) === 0;
            if (!$menu['cancelled']) {
                $commercial[] = new BillLine((int) $menu['id'], BillLineType::Menu, $menu['name'], 1, $menu['selling_price'], array_map(static fn (array $item): BillSelection => new BillSelection($item['name'], (int) $item['quantity']), $menu['items']));
            }
        }

        return [
            'order' => $order, 'items' => $items, 'menus' => $menus, 'commercial' => $commercial,
            'total' => BillMath::revenue($commercial),
            'outstanding' => count(array_filter($items, static fn (array $item): bool => !in_array($item['status'], ['SERVED', 'CANCELLED'], true))),
        ];
    }
}
