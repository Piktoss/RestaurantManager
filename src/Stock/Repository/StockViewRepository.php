<?php

declare(strict_types=1);

namespace App\Stock\Repository;

use App\Shared\DTO\Listing;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class StockViewRepository
{
    public function __construct(private Connection $db)
    {
    }

    public function movements(?int $ingredientId = null, bool $manager = false, int $page = 1, ?string $type = null): Listing
    {
        $where = 'WHERE 1 = 1';
        $params = [];
        if ($ingredientId !== null) {
            $where .= ' AND m.ingredient_id = :ingredient';
            $params['ingredient'] = $ingredientId;
        }
        if ($type !== null) {
            $where .= ' AND m.type = :type';
            $params['type'] = $type;
        }
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM stock_movement m '.$where, $params);
        $page = max(1, min($page, max(1, (int) ceil($total / 24))));
        $fields = 'm.id, m.type, m.quantity, m.reason, m.created_at, i.name, i.unit, u.first_name, u.last_name, m.production_batch_id, m.purchase_item_id, m.order_ingredient_id, m.inventory_item_id';
        if ($manager) {
            $fields .= ', m.unit_cost_snapshot';
        }
        $rows = $this->db->fetchAllAssociative('SELECT '.$fields.' FROM stock_movement m JOIN ingredient i ON i.id = m.ingredient_id JOIN app_user u ON u.id = m.created_by_id '.$where.' ORDER BY m.created_at DESC, m.id DESC LIMIT 24 OFFSET '.(($page - 1) * 24), $params);

        return new Listing($rows, $total, $page);
    }

    public function batches(bool $manager): array
    {
        return $this->db->fetchAllAssociative('SELECT b.id, b.planned_quantity, b.produced_quantity, b.created_at, i.name, i.unit, u.first_name, u.last_name'.($manager ? ', b.total_cost' : '').' FROM production_batch b JOIN ingredient i ON i.id = b.ingredient_id JOIN app_user u ON u.id = b.prepared_by_id ORDER BY b.created_at DESC, b.id DESC LIMIT 24');
    }

    public function inventories(): array
    {
        return $this->db->fetchAllAssociative('SELECT v.id, v.reference, v.status, v.created_at, v.validated_at, u.first_name, u.last_name FROM inventory v JOIN app_user u ON u.id = v.created_by_id ORDER BY v.created_at DESC, v.id DESC LIMIT 100');
    }

    public function inventory(int $id): array
    {
        return $this->db->fetchAssociative('SELECT id, reference, status, created_at, validated_at FROM inventory WHERE id = ?', [$id]) ?: throw new NotFoundHttpException();
    }

    public function inventoryLines(int $id): array
    {
        return $this->db->fetchAllAssociative('SELECT l.id, l.ingredient_id, l.expected_quantity, l.counted_quantity, i.name, i.unit, i.reserved_quantity FROM inventory_item l JOIN ingredient i ON i.id = l.ingredient_id WHERE l.inventory_id = ? ORDER BY i.name', [$id]);
    }
}
