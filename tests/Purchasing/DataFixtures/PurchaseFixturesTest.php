<?php

declare(strict_types=1);

namespace App\Tests\Purchasing\DataFixtures;

use App\Tests\Shared\DataFixtures\FixtureDatabaseTestCase;

final class PurchaseFixturesTest extends FixtureDatabaseTestCase
{
    public function testProductsAndReceivedPurchases(): void
    {
        self::assertSame(4, (int) $this->database->fetchOne('SELECT count(*) FROM supplier WHERE is_active'));
        self::assertSame(45, (int) $this->database->fetchOne('SELECT count(*) FROM purchased_product'));
        self::assertSame(7, (int) $this->database->fetchOne("SELECT count(*) FROM purchase WHERE status = 'RECEIVED' AND received_at >= created_at"));
        self::assertSame(1, (int) $this->database->fetchOne("SELECT count(*) FROM purchase WHERE status = 'ORDERED' AND received_at IS NULL"));
        self::assertSame(46, (int) $this->database->fetchOne('SELECT count(*) FROM purchase_item'));
        $this->assertNoRows(<<<'SQL'
            SELECT i.name FROM ingredient i
            LEFT JOIN purchased_product p ON p.ingredient_id = i.id
            WHERE i.type = 'RAW' GROUP BY i.id HAVING count(p.id) = 0
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT p.name FROM purchased_product p JOIN ingredient i ON i.id = p.ingredient_id
            WHERE i.type <> 'RAW' OR p.package_quantity <= 0 OR p.allergen_status <> 'UNKNOWN'
                OR p.allergens IS NOT NULL OR p.traces IS NOT NULL OR p.barcode IS NOT NULL OR p.last_synced_at IS NOT NULL
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT pi.id FROM purchase_item pi JOIN purchase p ON p.id = pi.purchase_id
            LEFT JOIN stock_movement m ON m.purchase_item_id = pi.id
            GROUP BY pi.id, p.status HAVING count(m.id) <> CASE WHEN p.status = 'RECEIVED' THEN 1 ELSE 0 END
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT m.id FROM stock_movement m
            JOIN purchase_item pi ON pi.id = m.purchase_item_id
            JOIN purchased_product pp ON pp.id = pi.product_id
            JOIN purchase p ON p.id = pi.purchase_id
            JOIN app_user u ON u.id = m.created_by_id
            WHERE m.type <> 'PURCHASE' OR m.ingredient_id <> pp.ingredient_id OR u.role <> 'MANAGER'
                OR m.quantity <> pi.quantity * pi.package_quantity_snapshot
                OR m.unit_cost_snapshot <> round(pi.unit_price / pi.package_quantity_snapshot, 8)
                OR m.created_at <> p.received_at
            SQL);
    }
}
