<?php

declare(strict_types=1);

namespace App\Order\Repository;

use App\Order\Entity\OrderedMenu;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Shared\Exception\RecordNotFound;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class OrderRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function tableHasOpenOrder(int $id): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT EXISTS(SELECT 1 FROM customer_order WHERE table_id = ? AND status IN ('DRAFT', 'CONFIRMED'))", [$id]);
    }

    /** @return list<OrderItem> */
    public function items(int $orderId): array
    {
        return $this->entities(OrderItem::class, 'IDENTITY(e.order) = :id', $orderId);
    }

    /** @return list<OrderedMenu> */
    public function menus(int $orderId): array
    {
        return $this->entities(OrderedMenu::class, 'IDENTITY(e.order) = :id', $orderId);
    }

    /** @return list<OrderItem> */
    public function menuItems(int $id): array
    {
        return $this->entities(OrderItem::class, 'IDENTITY(e.orderedMenu) = :id', $id);
    }

    /** @return list<OrderIngredient> */
    public function requirements(int $itemId): array
    {
        return $this->entities(OrderIngredient::class, 'IDENTITY(e.orderItem) = :id', $itemId);
    }

    public function orderIdForItem(int $id): int
    {
        $value = $this->em->getConnection()->fetchOne('SELECT order_id FROM order_item WHERE id = ?', [$id]);

        return $value === false ? throw new RecordNotFound('Order item not found.') : (int) $value;
    }

    public function orderIdForMenu(int $id): int
    {
        $value = $this->em->getConnection()->fetchOne('SELECT order_id FROM ordered_menu WHERE id = ?', [$id]);

        return $value === false ? throw new RecordNotFound('Ordered menu not found.') : (int) $value;
    }

    /** @return list<int> */
    public function ingredientIds(int $orderId): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT DISTINCT r.ingredient_id FROM order_ingredient r JOIN order_item item ON item.id = r.order_item_id WHERE item.order_id = ? ORDER BY r.ingredient_id', [$orderId]));
    }

    public function servedLedgerComplete(int $orderId): bool
    {
        return !(bool) $this->em->getConnection()->fetchOne(<<<'SQL'
            SELECT EXISTS(SELECT 1 FROM order_item item WHERE item.order_id = ? AND item.status = 'SERVED'
                AND (NOT EXISTS(SELECT 1 FROM order_ingredient r WHERE r.order_item_id = item.id)
                    OR EXISTS(SELECT r.id FROM order_ingredient r LEFT JOIN stock_movement m
                        ON m.order_ingredient_id = r.id AND m.type = 'SERVING'
                        WHERE r.order_item_id = item.id GROUP BY r.id
                        HAVING count(m.id) <> 1 OR coalesce(sum(-m.quantity), 0) <> r.quantity
                            OR max(m.unit_cost_snapshot) <> r.unit_cost_snapshot)))
            SQL, [$orderId]);
    }

    public function actualSoldCost(int $orderId): string
    {
        return $this->em->getConnection()->fetchOne(<<<'SQL'
            SELECT coalesce(sum(-m.quantity * m.unit_cost_snapshot), 0)::text
            FROM stock_movement m JOIN order_ingredient r ON r.id = m.order_ingredient_id
            JOIN order_item item ON item.id = r.order_item_id
            WHERE item.order_id = ? AND item.status = 'SERVED' AND m.type = 'SERVING'
            SQL, [$orderId]);
    }

    public function tableHasClosedOrder(int $id): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT EXISTS(SELECT 1 FROM customer_order WHERE table_id = ? AND status = 'CLOSED')", [$id]);
    }

    private function entities(string $class, string $where, int $id): array
    {
        return $this->em->createQuery('SELECT e FROM '.$class.' e WHERE '.$where.' ORDER BY e.id')
            ->setParameter('id', $id)->setHint(Query::HINT_REFRESH, true)->getResult();
    }
}
