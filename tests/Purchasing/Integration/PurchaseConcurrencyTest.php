<?php

declare(strict_types=1);

namespace App\Tests\Purchasing\Integration;

use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Service\PurchaseService;
use App\Shared\Enum\Unit;
use App\Tests\Shared\Support\BusinessTestCase;
use App\Tests\Shared\Support\ConcurrentBusinessOperations;

final class PurchaseConcurrencyTest extends BusinessTestCase
{
    use ConcurrentBusinessOperations;

    public function testConcurrentReceiptAppliesEachLineAndItsValuationExactlyOnce(): void
    {
        $manager = $this->staff();
        $ingredient = new Ingredient('Purchased raw ingredient', IngredientType::Raw, Unit::Gram);
        $supplier = new Supplier('Offline local supplier');
        $this->save($ingredient, $supplier);
        $large = new PurchasedProduct($ingredient, 'Large local package', '1000.000', brand: 'First brand');
        $small = new PurchasedProduct($ingredient, 'Small local package', '500.000', brand: 'Second brand');
        $this->save($large, $small);
        $purchases = self::getContainer()->get(PurchaseService::class);

        $opening = $purchases->create($manager, $supplier->getId(), [
            ['productId' => $large->getId(), 'quantity' => '1.000', 'unitPrice' => '10.00'],
        ]);
        $purchases->order($manager, $opening->getId());
        $purchases->receive($manager, $opening->getId());
        self::assertSame('1000.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame('0.01000000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));

        $purchase = $purchases->create($manager, $supplier->getId(), [
            ['productId' => $large->getId(), 'quantity' => '1.000', 'unitPrice' => '20.00'],
            ['productId' => $small->getId(), 'quantity' => '2.000', 'unitPrice' => '6.50'],
        ]);
        self::assertSame('DRAFT', $this->db()->fetchOne('SELECT status FROM purchase WHERE id = ?', [$purchase->getId()]));
        $purchases->order($manager, $purchase->getId());
        self::assertSame('ORDERED', $this->db()->fetchOne('SELECT status FROM purchase WHERE id = ?', [$purchase->getId()]));
        self::assertSame('1000.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame(0, (int) $this->db()->fetchOne(
            'SELECT count(*) FROM stock_movement m JOIN purchase_item pi ON pi.id = m.purchase_item_id WHERE pi.purchase_id = ?',
            [$purchase->getId()],
        ));

        $operation = ['operation' => 'receive_purchase', 'actor' => $manager->getId(), 'purchase' => $purchase->getId()];
        $this->db()->beginTransaction();
        $this->db()->executeQuery('SELECT pg_advisory_xact_lock(33705, 1)')->free();
        $results = $this->raceBusinessOperations($this->db(), [$operation, $operation]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['ALREADY_RECEIVED', 'OK'], $statuses);
        $alreadyReceived = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'ALREADY_RECEIVED'));
        self::assertNotSame('', trim($alreadyReceived[0]['message']));
        self::assertSame('RECEIVED', $this->db()->fetchOne('SELECT status FROM purchase WHERE id = ?', [$purchase->getId()]));
        self::assertNotNull($this->db()->fetchOne('SELECT received_at FROM purchase WHERE id = ?', [$purchase->getId()]));
        self::assertSame('3000.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame('0.01433333', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame(3, (int) $this->db()->fetchOne("SELECT count(*) FROM stock_movement WHERE type = 'PURCHASE'"));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT pi.id FROM purchase_item pi
            LEFT JOIN stock_movement m ON m.purchase_item_id = pi.id
            WHERE pi.purchase_id = ?
            GROUP BY pi.id HAVING count(m.id) <> 1
                OR bool_or(m.type <> 'PURCHASE' OR m.quantity <> pi.quantity * pi.package_quantity_snapshot
                    OR m.ingredient_id <> (SELECT ingredient_id FROM purchased_product WHERE id = pi.product_id))
            SQL, [$purchase->getId()]));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id
            GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)
                OR i.stock_quantity < 0 OR i.reserved_quantity <> 0
            SQL));
    }
}
