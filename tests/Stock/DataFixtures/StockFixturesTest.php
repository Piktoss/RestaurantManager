<?php

declare(strict_types=1);

namespace App\Tests\Stock\DataFixtures;

use App\Tests\Shared\DataFixtures\FixtureDatabaseTestCase;

final class StockFixturesTest extends FixtureDatabaseTestCase
{
    public function testPhysicalLedgerAndWeightedAverageCosts(): void
    {
        self::assertSame(
            ['PRODUCTION_INPUT' => 46, 'PRODUCTION_OUTPUT' => 9, 'PURCHASE' => 45, 'WASTE' => 1],
            array_map('intval', $this->database->fetchAllKeyValue('SELECT type, count(*) FROM stock_movement GROUP BY type ORDER BY type')),
        );
        $this->assertNoRows(<<<'SQL'
            SELECT i.name FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id
            GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)
                OR i.stock_quantity < 0 OR i.reserved_quantity <> 0
            SQL);
        // Replay persisted events in PostgreSQL numeric arithmetic, including rounding at each receipt.
        // Purchase value comes from invoice snapshots; prepared value comes from actual batch costs.
        $this->assertNoRows(<<<'SQL'
            WITH RECURSIVE events AS (
                SELECT m.*, row_number() OVER (PARTITION BY m.ingredient_id ORDER BY m.created_at, m.id) AS sequence,
                    CASE WHEN m.type = 'PURCHASE' THEN pi.quantity * pi.unit_price
                         WHEN m.type = 'PRODUCTION_OUTPUT' THEN b.total_cost ELSE 0 END AS incoming_value
                FROM stock_movement m
                LEFT JOIN purchase_item pi ON pi.id = m.purchase_item_id
                LEFT JOIN production_batch b ON b.id = m.production_batch_id
            ), ledger AS (
                SELECT i.id AS ingredient_id, 0::bigint AS sequence, 0::numeric AS balance, 0::numeric AS cost
                FROM ingredient i
                UNION ALL
                SELECT l.ingredient_id, e.sequence, l.balance + e.quantity,
                    CASE WHEN e.quantity > 0 THEN round((l.balance * l.cost + e.incoming_value) / (l.balance + e.quantity), 8)
                         ELSE l.cost END
                FROM ledger l JOIN events e ON e.ingredient_id = l.ingredient_id AND e.sequence = l.sequence + 1
            )
            SELECT i.name, l.sequence, l.balance, l.cost FROM ledger l JOIN ingredient i ON i.id = l.ingredient_id
            LEFT JOIN events e ON e.ingredient_id = l.ingredient_id AND e.sequence = l.sequence
            WHERE l.balance < 0
                OR (e.quantity < 0 AND e.unit_cost_snapshot <> l.cost)
                OR (NOT EXISTS (SELECT 1 FROM events n WHERE n.ingredient_id = l.ingredient_id AND n.sequence > l.sequence)
                    AND (l.balance <> i.stock_quantity OR l.cost <> i.unit_cost))
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT m.id FROM stock_movement m JOIN app_user u ON u.id = m.created_by_id
            WHERE (m.type = 'PURCHASE' AND (m.quantity <= 0 OR m.purchase_item_id IS NULL OR u.role <> 'MANAGER'))
                OR (m.type = 'PRODUCTION_INPUT' AND (m.quantity >= 0 OR m.production_batch_id IS NULL OR u.role <> 'CHEF'))
                OR (m.type = 'PRODUCTION_OUTPUT' AND (m.quantity <= 0 OR m.production_batch_id IS NULL OR u.role <> 'CHEF'))
                OR (m.type = 'WASTE' AND (m.quantity >= 0 OR m.reason IS NULL OR u.role <> 'CHEF'))
                OR m.order_ingredient_id IS NOT NULL OR m.inventory_item_id IS NOT NULL
            SQL);
        self::assertSame('100.000', $this->database->fetchOne("SELECT stock_quantity FROM ingredient WHERE name = 'Filet de poisson blanc'"));
        self::assertSame('60.000', $this->database->fetchOne("SELECT stock_quantity FROM ingredient WHERE name = 'Pesto basilic et noix'"));
        self::assertSame('6700.000', $this->database->fetchOne("SELECT stock_quantity FROM ingredient WHERE name = 'Sauce tomate maison'"));
        self::assertSame('0.00866667', $this->database->fetchOne("SELECT unit_cost FROM ingredient WHERE name = 'Tomate ronde'"));
        self::assertSame('0.00820000', $this->database->fetchOne("SELECT unit_cost FROM ingredient WHERE name = 'Farine de blé'"));
        self::assertSame('0.00840000', $this->database->fetchOne("SELECT unit_cost FROM ingredient WHERE name = 'Lait entier'"));
    }

    public function testProductionRecipesActualYieldsAndWaste(): void
    {
        self::assertSame(9, (int) $this->database->fetchOne('SELECT count(*) FROM production_batch'));
        $this->assertNoRows(<<<'SQL'
            SELECT b.id FROM production_batch b JOIN ingredient i ON i.id = b.ingredient_id
            JOIN app_user u ON u.id = b.prepared_by_id
            WHERE i.type <> 'PREPARED' OR u.role <> 'CHEF' OR b.planned_quantity <= 0 OR b.produced_quantity <= 0
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT b.id FROM production_batch b LEFT JOIN stock_movement m ON m.production_batch_id = b.id
            GROUP BY b.id HAVING count(*) FILTER (WHERE m.type = 'PRODUCTION_OUTPUT') <> 1
                OR b.total_cost <> round(sum(-m.quantity * m.unit_cost_snapshot) FILTER (WHERE m.type = 'PRODUCTION_INPUT'), 8)
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT m.id FROM stock_movement m JOIN production_batch b ON b.id = m.production_batch_id
            WHERE m.created_by_id <> b.prepared_by_id OR m.created_at <> b.created_at
                OR (m.type = 'PRODUCTION_OUTPUT' AND (m.ingredient_id <> b.ingredient_id
                    OR m.quantity <> b.produced_quantity OR m.unit_cost_snapshot <> round(b.total_cost / b.produced_quantity, 8)))
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT b.id, c.component_ingredient_id FROM production_batch b
            JOIN ingredient p ON p.id = b.ingredient_id
            JOIN ingredient_component c ON c.parent_ingredient_id = p.id
            LEFT JOIN stock_movement m ON m.production_batch_id = b.id
                AND m.ingredient_id = c.component_ingredient_id AND m.type = 'PRODUCTION_INPUT'
            GROUP BY b.id, c.id, p.id HAVING count(m.id) <> 1
                OR -sum(m.quantity) <> round(c.quantity * b.planned_quantity / p.yield_quantity, 3)
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT m.id FROM stock_movement m JOIN production_batch b ON b.id = m.production_batch_id
            LEFT JOIN ingredient_component c ON c.parent_ingredient_id = b.ingredient_id AND c.component_ingredient_id = m.ingredient_id
            WHERE m.type = 'PRODUCTION_INPUT' AND c.id IS NULL
            SQL);
        // Sauce consumes the prepared bouillon once; no recursive raw consumption is posted.
        self::assertSame(2, (int) $this->database->fetchOne(<<<'SQL'
            SELECT count(*) FROM stock_movement m JOIN production_batch b ON b.id = m.production_batch_id
            JOIN ingredient p ON p.id = b.ingredient_id JOIN ingredient c ON c.id = m.ingredient_id
            WHERE p.name = 'Sauce tomate maison' AND c.name = 'Bouillon de légumes' AND m.type = 'PRODUCTION_INPUT'
            SQL));
        self::assertSame(1, (int) $this->database->fetchOne(<<<'SQL'
            SELECT count(*) FROM production_batch b JOIN ingredient i ON i.id = b.ingredient_id
            WHERE i.name = 'Sauce tomate maison' AND b.planned_quantity = 5000 AND b.produced_quantity = 4500
            SQL));
        self::assertSame(1, (int) $this->database->fetchOne(<<<'SQL'
            SELECT count(*) FROM stock_movement m JOIN ingredient i ON i.id = m.ingredient_id
            WHERE m.type = 'WASTE' AND i.type = 'PREPARED' AND i.unit = 'ml' AND m.quantity = -200
                AND m.reason IS NOT NULL AND m.unit_cost_snapshot = i.unit_cost
            SQL));
    }
}
