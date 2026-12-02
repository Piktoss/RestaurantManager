<?php

declare(strict_types=1);

namespace App\Order\Repository;

use App\Shared\DTO\Listing;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class OperationsViewRepository
{
    public function __construct(private Connection $db)
    {
    }

    public function overview(): array
    {
        return [
            'tables' => (int) $this->db->fetchOne("SELECT count(*) FROM customer_order WHERE status IN ('DRAFT','CONFIRMED')"),
            'available' => (int) $this->db->fetchOne('SELECT count(*) FROM dish WHERE is_active AND is_available'),
            'low' => (int) $this->db->fetchOne('SELECT count(*) FROM ingredient WHERE is_active AND stock_quantity - reserved_quantity < minimum_stock'),
            'tickets' => $this->db->fetchAllKeyValue("SELECT i.status, count(*) FROM order_item i JOIN customer_order o ON o.id = i.order_id WHERE o.status IN ('DRAFT','CONFIRMED') AND i.status IN ('PENDING','PREPARING','READY') GROUP BY i.status"),
            'activity' => $this->db->fetchAllAssociative('SELECT m.type, m.quantity, m.created_at, i.name, i.unit FROM stock_movement m JOIN ingredient i ON i.id = m.ingredient_id ORDER BY m.created_at DESC, m.id DESC LIMIT 6'),
        ];
    }

    public function tables(): array
    {
        return $this->db->fetchAllAssociative("SELECT t.id, t.number, t.capacity, t.is_active, o.id AS order_id, o.reference FROM restaurant_table t LEFT JOIN customer_order o ON o.table_id = t.id AND o.status IN ('DRAFT','CONFIRMED') ORDER BY t.number");
    }

    public function orders(string $status, int $page = 1): Listing
    {
        $where = $status === 'CLOSED' ? "o.status = 'CLOSED'" : "o.status IN ('DRAFT','CONFIRMED')";
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM customer_order o WHERE '.$where);
        $page = max(1, min($page, max(1, (int) ceil($total / 24))));
        $rows = $this->db->fetchAllAssociative('SELECT o.id, o.reference, o.status, o.created_at, o.closed_at, t.number AS table_number, u.first_name, u.last_name FROM customer_order o JOIN restaurant_table t ON t.id = o.table_id JOIN app_user u ON u.id = o.waiter_id WHERE '.$where.' ORDER BY o.created_at DESC, o.id DESC LIMIT 24 OFFSET '.(($page - 1) * 24));

        return new Listing($rows, $total, $page);
    }

    public function order(int $id): array
    {
        return $this->db->fetchAssociative('SELECT o.id, o.reference, o.status, o.created_at, o.closed_at, t.number AS table_number FROM customer_order o JOIN restaurant_table t ON t.id = o.table_id WHERE o.id = ?', [$id]) ?: throw new NotFoundHttpException();
    }

    public function items(int $orderId): array
    {
        return $this->db->fetchAllAssociative('SELECT id, dish_name_snapshot AS name, quantity, unit_price, status, notes, ordered_menu_id, created_at FROM order_item WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    public function orderedMenus(int $orderId): array
    {
        return $this->db->fetchAllAssociative('SELECT id, menu_name_snapshot AS name, selling_price FROM ordered_menu WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    public function tickets(): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT i.id, i.order_id, i.dish_name_snapshot AS name, i.quantity, i.status, i.notes, i.created_at,
                i.ordered_menu_id, m.menu_name_snapshot AS menu_name, t.number AS table_number,
                EXISTS(SELECT 1 FROM order_item served WHERE served.ordered_menu_id = i.ordered_menu_id AND served.status = 'SERVED') AS menu_started
            FROM order_item i JOIN customer_order o ON o.id = i.order_id JOIN restaurant_table t ON t.id = o.table_id
            LEFT JOIN ordered_menu m ON m.id = i.ordered_menu_id
            WHERE i.status IN ('PENDING','PREPARING','READY') AND o.status IN ('DRAFT','CONFIRMED')
            ORDER BY i.created_at, i.id
            SQL);
    }

    public function cancellationItems(int $orderId, string $kind, int $id): array
    {
        $column = $kind === 'menu' ? 'ordered_menu_id' : 'id';

        return $this->db->fetchAllAssociative('SELECT id, dish_name_snapshot AS name, quantity, status, notes FROM order_item WHERE order_id = ? AND '.$column.' = ? ORDER BY id', [$orderId, $id]);
    }
}
