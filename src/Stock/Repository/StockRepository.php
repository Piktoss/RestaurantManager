<?php

declare(strict_types=1);

namespace App\Stock\Repository;

use Doctrine\DBAL\Connection;

final readonly class StockRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function hasValuation(int $ingredientId): bool
    {
        return (bool) $this->connection->fetchOne("SELECT EXISTS(SELECT 1 FROM stock_movement WHERE ingredient_id = ? AND type IN ('PURCHASE', 'PRODUCTION_OUTPUT'))", [$ingredientId]);
    }

    public function outstanding(int $ingredientId): string
    {
        // Parent status must never hide an unreleased item reservation.
        return $this->connection->fetchOne(<<<'SQL'
            SELECT coalesce(sum(oi.quantity), 0)::text FROM order_ingredient oi
            JOIN order_item item ON item.id = oi.order_item_id
            WHERE oi.ingredient_id = ? AND item.status IN ('PENDING', 'PREPARING', 'READY')
            SQL, [$ingredientId]);
    }

    /** @return list<int> */
    public function requirementIds(int $itemId): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM order_ingredient WHERE order_item_id = ? ORDER BY id', [$itemId]));
    }

    public function hasRequirementMovement(int $id): bool
    {
        return (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT 1 FROM stock_movement WHERE order_ingredient_id = ?)', [$id]);
    }

    public function batchCompleted(int $id): bool
    {
        return (bool) $this->connection->fetchOne("SELECT EXISTS(SELECT 1 FROM stock_movement WHERE production_batch_id = ? AND type = 'PRODUCTION_OUTPUT')", [$id]);
    }

    public function sourceWasApplied(string $column, int $id, string $type, int $ingredientId): bool
    {
        if (!in_array($column, ['purchase_item_id', 'production_batch_id', 'inventory_item_id'], true)) {
            throw new \LogicException('Unsupported movement source.');
        }

        return (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT 1 FROM stock_movement WHERE '.$column.' = ? AND type = ? AND ingredient_id = ?)', [$id, $type, $ingredientId]);
    }
}
