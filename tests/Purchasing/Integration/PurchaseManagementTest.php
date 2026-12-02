<?php

declare(strict_types=1);

namespace App\Tests\Purchasing\Integration;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\Purchase;
use App\Purchasing\Entity\PurchaseItem;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Enum\AllergenStatus;
use App\Purchasing\Enum\PurchaseStatus;
use App\Purchasing\Exception\AlreadyReceived;
use App\Purchasing\Service\PurchaseService;
use App\Purchasing\Service\PurchasingCatalogService;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Tests\Shared\Support\BusinessTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PurchaseManagementTest extends BusinessTestCase
{
    public function testSupplierRegistrationUpdateAndDeactivationPreserveItsIdentity(): void
    {
        $actor = $this->staff();
        $supplier = $this->catalog()->saveSupplier($actor, null, ' Fournisseur ', 'contact@supplier.test', '0522000000', 'Casablanca');
        $updated = $this->catalog()->saveSupplier($actor, $supplier->getId(), 'Nouveau nom', address: 'Rabat', active: false);
        self::assertSame($supplier->getId(), $updated->getId());
        self::assertSame('Nouveau nom', $updated->name);
        self::assertSame('Rabat', $updated->address);
        self::assertFalse($updated->isActive);
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM supplier'));
    }

    public function testProductsUseRawCanonicalQuantitiesAndOptionalOfflineMetadata(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $first = $this->catalog()->saveProduct($actor, null, $ingredient->getId(), ' Colis A ', '1.25', 'kg', 'Marque A');
        $second = $this->catalog()->saveProduct($actor, null, $ingredient->getId(), 'Colis B', '500', Unit::Gram, 'Marque B');
        self::assertSame('1250.000', $first->packageQuantity);
        self::assertSame('500.000', $second->packageQuantity);
        self::assertSame('Colis A', $first->name);
        self::assertNull($first->barcode);
        self::assertNull($first->allergens);
        self::assertNull($first->traces);
        self::assertSame(AllergenStatus::Unknown, $first->allergenStatus);
        self::assertNull($first->lastSyncedAt);
    }

    #[DataProvider('invalidPackageDefinitions')]
    public function testProductsRejectIncompatibleOrInvalidPackages(string $quantity, Unit|string $unit): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $this->expectException(\InvalidArgumentException::class);
        $this->catalog()->saveProduct($actor, null, $ingredient->getId(), 'Invalid', $quantity, $unit);
    }

    public static function invalidPackageDefinitions(): iterable
    {
        yield ['0', 'g'];
        yield ['-1', 'g'];
        yield ['0.0001', 'g'];
        yield ['1e3', 'g'];
        yield ['1', 'l'];
        yield ['1', 'piece'];
        yield ['1', 'oz'];
    }

    public function testPreparedAndInactiveIngredientsCannotBecomePurchasedProducts(): void
    {
        $actor = $this->staff();
        $prepared = new Ingredient('Prepared', IngredientType::Prepared, Unit::Gram, recipe: 'Cook.', yieldQuantity: '1');
        $inactive = new Ingredient('Inactive', IngredientType::Raw, Unit::Gram, isActive: false);
        $this->save($prepared, $inactive);
        foreach ([$prepared, $inactive] as $ingredient) {
            try {
                $this->catalog()->saveProduct($actor, null, $ingredient->getId(), 'Invalid product', '1', Unit::Gram);
                self::fail('Purchased products require an active raw ingredient.');
            } catch (BusinessRuleViolation) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM purchased_product'));
            }
        }
    }

    public function testProductUpdatesPreserveOptionalMetadataAndUsedProductIngredientIdentity(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $other = $this->ingredient('Other');
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $this->db()->executeStatement("UPDATE purchased_product SET allergens = '[\"milk\"]'::json, traces = '[\"nuts\"]'::json, allergen_status = 'KNOWN', last_synced_at = '2026-12-01T00:00:00Z' WHERE id = ?", [$product->getId()]);
        $updated = $this->catalog()->saveProduct($actor, $product->getId(), $ingredient->getId(), 'Renamed product', '500', Unit::Gram, 'New brand', '1234567890123');
        self::assertSame(['milk'], $updated->allergens);
        self::assertSame(['nuts'], $updated->traces);
        self::assertSame('2026-12-01', $updated->lastSyncedAt->format('Y-m-d'));
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($updated)]);
        $this->purchases()->order($actor, $purchase->getId());
        $this->purchases()->receive($actor, $purchase->getId());
        try {
            $this->catalog()->saveProduct($actor, $product->getId(), $other->getId(), 'Remapped', '500', Unit::Gram);
            self::fail('A historical product cannot be remapped to another ingredient.');
        } catch (BusinessRuleViolation) {
            self::assertSame($ingredient->getId(), (int) $this->db()->fetchOne('SELECT ingredient_id FROM purchased_product WHERE id = ?', [$product->getId()]));
            self::assertSame('500.000', $this->db()->fetchOne('SELECT package_quantity_snapshot FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]));
        }
    }

    public function testDraftAndOrderedPurchasesDoNotIncreaseStockUntilAtomicReceipt(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product, '2', '10')]);
        self::assertSame(PurchaseStatus::Draft, $purchase->status);
        self::assertSame('0.000', $this->balance($ingredient->getId()));
        $ordered = $this->purchases()->order($actor, $purchase->getId());
        self::assertSame(PurchaseStatus::Ordered, $ordered->status);
        self::assertSame('0.000', $this->balance($ingredient->getId()));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        $received = $this->purchases()->receive($actor, $purchase->getId());
        self::assertSame(PurchaseStatus::Received, $received->status);
        self::assertNotNull($received->receivedAt);
        self::assertGreaterThanOrEqual($received->createdAt, $received->receivedAt);
        self::assertSame('2000.000', $this->balance($ingredient->getId()));
        self::assertSame('0.01000000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement WHERE purchase_item_id IS NOT NULL'));
        self::assertSame('20.00', $this->purchases()->total($actor, $purchase->getId()));
    }

    public function testMultipleBrandsForSameIngredientUseExactWeightedAverage(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $first = $this->product($actor, $ingredient, '1000', 'Brand A');
        $second = $this->product($actor, $ingredient, '500', 'Brand B');
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($first, '1', '10'), $this->line($second, '2', '8')]);
        $this->purchases()->order($actor, $purchase->getId());
        $this->purchases()->receive($actor, $purchase->getId());
        self::assertSame('2000.000', $this->balance($ingredient->getId()));
        self::assertSame('0.01300000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));
        self::assertSame('26.00', $this->purchases()->total($actor, $purchase->getId()));
        self::assertSame([], $this->db()->fetchAllAssociative('SELECT i.id FROM ingredient i LEFT JOIN stock_movement m ON m.ingredient_id = i.id GROUP BY i.id HAVING i.stock_quantity <> coalesce(sum(m.quantity), 0)'));
    }

    public function testPurchaseTotalsRoundOnceAfterSummingFractionalPackageValues(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $first = $this->product($actor, $ingredient, '1000', 'A');
        $second = $this->product($actor, $ingredient, '1000', 'B');
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($first, '0.5', '0.01'), $this->line($second, '0.5', '0.01')]);
        self::assertSame('0.01', $this->purchases()->total($actor, $purchase->getId()));
        $this->purchases()->order($actor, $purchase->getId());
        $this->purchases()->receive($actor, $purchase->getId());
        self::assertSame('1000.000', $this->balance($ingredient->getId()));
        self::assertSame('0.00001000', $this->db()->fetchOne('SELECT unit_cost FROM ingredient WHERE id = ?', [$ingredient->getId()]));
    }

    public function testPackageSnapshotIsCapturedAtOrderingAndSurvivesLaterProductEdits(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product)]);
        $this->catalog()->saveProduct($actor, $product->getId(), $ingredient->getId(), 'Product', '2000', Unit::Gram);
        $this->purchases()->order($actor, $purchase->getId());
        self::assertSame('2000.000', $this->db()->fetchOne('SELECT package_quantity_snapshot FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]));
        $this->catalog()->saveProduct($actor, $product->getId(), $ingredient->getId(), 'Edited package', '3000', Unit::Gram);
        $this->purchases()->receive($actor, $purchase->getId());
        self::assertSame('2000.000', $this->balance($ingredient->getId()));
        self::assertSame('2000.000', $this->db()->fetchOne('SELECT package_quantity_snapshot FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]));
    }

    public function testDraftLineReplacementKeepsUniqueProductPairsAndOrderingFreezesLines(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $first = $this->product($actor, $ingredient, '1000', 'A');
        $second = $this->product($actor, $ingredient, '500', 'B');
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($first)]);
        $lineId = $this->db()->fetchOne('SELECT id FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]);
        $this->purchases()->replaceLines($actor, $purchase->getId(), [$this->line($first, '2', '12'), $this->line($second, '1', '5')]);
        self::assertSame($lineId, $this->db()->fetchOne('SELECT id FROM purchase_item WHERE purchase_id = ? AND product_id = ?', [$purchase->getId(), $first->getId()]));
        self::assertSame(['quantity' => '2.000', 'unit_price' => '12.00'], $this->db()->fetchAssociative('SELECT quantity, unit_price FROM purchase_item WHERE purchase_id = ? AND product_id = ?', [$purchase->getId(), $first->getId()]));
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]));
        self::assertSame('29.00', $this->purchases()->total($actor, $purchase->getId()));
        $this->purchases()->order($actor, $purchase->getId());
        $this->expectException(BusinessRuleViolation::class);
        $this->purchases()->replaceLines($actor, $purchase->getId(), [$this->line($first)]);
    }

    public function testInvalidReplacementRollsBackEveryExistingLine(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product, '2', '5')]);
        $before = $this->db()->fetchAllAssociative('SELECT product_id, quantity, package_quantity_snapshot, unit_price FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]);
        try {
            $this->purchases()->replaceLines($actor, $purchase->getId(), [$this->line($product, '3', '7'), ['productId' => 999999, 'quantity' => '1', 'unitPrice' => '1']]);
            self::fail('Invalid lines cannot partly replace an existing purchase.');
        } catch (BusinessRuleViolation) {
            self::assertSame($before, $this->db()->fetchAllAssociative('SELECT product_id, quantity, package_quantity_snapshot, unit_price FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]));
            self::assertSame(PurchaseStatus::Draft->value, $this->db()->fetchOne('SELECT status FROM purchase WHERE id = ?', [$purchase->getId()]));
        }
    }

    public function testReceiptFailureOnOneIngredientRollsBackAllStockMovementsAndStatus(): void
    {
        $actor = $this->staff();
        $first = $this->ingredient('First');
        $second = $this->ingredient('Second');
        $supplier = $this->supplier($actor);
        $firstProduct = $this->product($actor, $first, '1');
        $secondProduct = $this->product($actor, $second, '1');
        $opening = $this->purchases()->create($actor, $supplier->getId(), [$this->line($secondProduct, '99999999999999999.999', '0')]);
        $this->purchases()->order($actor, $opening->getId());
        $this->purchases()->receive($actor, $opening->getId());
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($firstProduct, '1', '1'), $this->line($secondProduct, '0.001', '0')]);
        $this->purchases()->order($actor, $purchase->getId());
        try {
            $this->purchases()->receive($actor, $purchase->getId());
            self::fail('Every line in a receipt must be applied atomically.');
        } catch (\OverflowException) {
            self::assertSame('0.000', $this->balance($first->getId()));
            self::assertSame('99999999999999999.999', $this->balance($second->getId()));
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            self::assertSame(['status' => 'ORDERED', 'received_at' => null], $this->db()->fetchAssociative('SELECT status, received_at FROM purchase WHERE id = ?', [$purchase->getId()]));
        }
    }

    public function testPositiveInvoiceValueCannotBecomeFreeStockThroughCostRounding(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient, '1000000000');
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product, '1', '0.01')]);
        $this->purchases()->order($actor, $purchase->getId());
        try {
            $this->purchases()->receive($actor, $purchase->getId());
            self::fail('Positive invoice value cannot silently disappear at unit-cost storage precision.');
        } catch (BusinessRuleViolation $error) {
            self::assertStringContainsString('cannot be represented', $error->getMessage());
            self::assertSame('0.000', $this->balance($ingredient->getId()));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            self::assertSame(['status' => 'ORDERED', 'received_at' => null], $this->db()->fetchAssociative('SELECT status, received_at FROM purchase WHERE id = ?', [$purchase->getId()]));
        }
    }

    public function testReceivedPurchaseIsImmutableAndRepeatedReceiptIsExplicit(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product)]);
        $this->purchases()->order($actor, $purchase->getId());
        $this->purchases()->receive($actor, $purchase->getId());
        try {
            $this->purchases()->receive($actor, $purchase->getId());
            self::fail('Duplicate receipt must be explicit.');
        } catch (AlreadyReceived) {
            self::assertSame('1000.000', $this->balance($ingredient->getId()));
        }
        foreach (['replace', 'order', 'cancel'] as $operation) {
            try {
                match ($operation) {
                    'replace' => $this->purchases()->replaceLines($actor, $purchase->getId(), [$this->line($product, '2', '2')]),
                    'order' => $this->purchases()->order($actor, $purchase->getId()),
                    'cancel' => $this->purchases()->cancel($actor, $purchase->getId()),
                };
                self::fail('Received purchases cannot be mutated.');
            } catch (BusinessRuleViolation) {
                self::assertSame(PurchaseStatus::Received->value, $this->db()->fetchOne('SELECT status FROM purchase WHERE id = ?', [$purchase->getId()]));
                self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
            }
        }
    }

    #[DataProvider('receivedOrmMutations')]
    public function testDoctrineCannotRewriteReceivedPurchasesOrTheirHistoricalLines(string $mutation): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $other = $this->product($actor, $ingredient, '500', 'Other brand');
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product)]);
        $this->purchases()->order($actor, $purchase->getId());
        $this->purchases()->receive($actor, $purchase->getId());
        $managed = $this->em()->find(Purchase::class, $purchase->getId());
        $line = $managed->getItems()->first();
        if ($mutation === 'price') {
            $line->unitPrice = '999.00';
        } elseif ($mutation === 'delete') {
            $this->em()->remove($line);
        } elseif ($mutation === 'status') {
            $managed->status = PurchaseStatus::Draft;
        } else {
            $this->em()->persist(new PurchaseItem($managed, $this->em()->getReference(PurchasedProduct::class, $other->getId()), '1', '500', '10'));
        }
        $this->expectException(BusinessRuleViolation::class);
        $this->em()->flush();
    }

    public static function receivedOrmMutations(): iterable
    {
        yield ['price'];
        yield ['delete'];
        yield ['status'];
        yield ['insert'];
    }

    #[DataProvider('lazyParentMutations')]
    public function testReceivedLineGuardResolvesAnUninitializedPurchaseParent(string $mutation): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product)]);
        $this->purchases()->order($actor, $purchase->getId());
        $this->purchases()->receive($actor, $purchase->getId());
        $lineId = (int) $this->db()->fetchOne('SELECT id FROM purchase_item WHERE purchase_id = ?', [$purchase->getId()]);
        $this->em()->clear();
        $line = $this->em()->find(PurchaseItem::class, $lineId);
        if ($mutation === 'price') {
            $line->unitPrice = '999.00';
        } else {
            $this->em()->remove($line);
        }
        try {
            $this->em()->flush();
            self::fail('Loading only the line must not bypass received-purchase immutability.');
        } catch (BusinessRuleViolation) {
            self::assertSame('10.00', $this->db()->fetchOne('SELECT unit_price FROM purchase_item WHERE id = ?', [$lineId]));
            self::assertSame('1000.000', $this->balance($ingredient->getId()));
        }
    }

    public static function lazyParentMutations(): iterable
    {
        yield ['price'];
        yield ['delete'];
    }

    #[DataProvider('cancellableStates')]
    public function testCancellingUnreceivedPurchaseNeverChangesStock(bool $ordered): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product)]);
        if ($ordered) {
            $this->purchases()->order($actor, $purchase->getId());
        }
        self::assertSame(PurchaseStatus::Cancelled, $this->purchases()->cancel($actor, $purchase->getId())->status);
        self::assertSame('0.000', $this->balance($ingredient->getId()));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
        $this->expectException(BusinessRuleViolation::class);
        $this->purchases()->receive($actor, $purchase->getId());
    }

    public static function cancellableStates(): iterable
    {
        yield [false];
        yield [true];
    }

    public function testDraftPurchaseCannotBeReceivedBeforeOrdering(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $purchase = $this->purchases()->create($actor, $supplier->getId(), [$this->line($product)]);
        $this->expectException(BusinessRuleViolation::class);
        $this->purchases()->receive($actor, $purchase->getId());
    }

    #[DataProvider('invalidLineDefinitions')]
    public function testMalformedPurchaseLinesCannotCreatePartialPurchase(string $quantity, string $price, bool $duplicate): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->supplier($actor);
        $product = $this->product($actor, $ingredient);
        $lines = [$this->line($product, $quantity, $price)];
        if ($duplicate) {
            $lines[] = $lines[0];
        }
        try {
            $this->purchases()->create($actor, $supplier->getId(), $lines);
            self::fail('Invalid line definitions must be rejected atomically.');
        } catch (BusinessRuleViolation|\InvalidArgumentException) {
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM purchase'));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM purchase_item'));
        }
    }

    public static function invalidLineDefinitions(): iterable
    {
        yield ['0', '1', false];
        yield ['-1', '1', false];
        yield ['1e3', '1', false];
        yield ['1', '-1', false];
        yield ['1', '1', true];
    }

    public function testInactiveSupplierCannotBeUsedForANewPurchase(): void
    {
        $actor = $this->staff();
        $ingredient = $this->ingredient();
        $supplier = $this->catalog()->saveSupplier($actor, null, 'Inactive supplier', active: false);
        $product = $this->product($actor, $ingredient);
        $this->expectException(BusinessRuleViolation::class);
        $this->purchases()->create($actor, $supplier->getId(), [$this->line($product)]);
    }

    #[DataProvider('employeeRoles')]
    public function testOnlyManagersCanManagePurchasesAndSupplierCatalog(UserRole $role): void
    {
        $actor = $this->staff($role);
        foreach (['catalog', 'purchase', 'total'] as $operation) {
            try {
                match ($operation) {
                    'catalog' => $this->catalog()->saveSupplier($actor, null, 'Forbidden'),
                    'purchase' => $this->purchases()->create($actor, 1, []),
                    'total' => $this->purchases()->total($actor, 1),
                };
                self::fail('Only managers may manage purchasing.');
            } catch (AccessDeniedException) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM supplier'));
            }
        }
    }

    public static function employeeRoles(): iterable
    {
        yield [UserRole::Chef];
        yield [UserRole::Waiter];
    }

    public function testDeactivatedManagerCannotUseAStaleActorForPurchasing(): void
    {
        $actor = $this->staff();
        $this->db()->executeStatement('UPDATE app_user SET is_active = false WHERE id = ?', [$actor->getId()]);
        $this->expectException(AccessDeniedException::class);
        $this->catalog()->saveSupplier($actor, null, 'Forbidden');
    }

    private function catalog(): PurchasingCatalogService
    {
        return self::getContainer()->get(PurchasingCatalogService::class);
    }

    private function purchases(): PurchaseService
    {
        return self::getContainer()->get(PurchaseService::class);
    }

    private function ingredient(string $name = 'Raw'): Ingredient
    {
        $ingredient = new Ingredient($name, IngredientType::Raw, Unit::Gram);
        $this->save($ingredient);

        return $ingredient;
    }

    private function supplier(User $actor): Supplier
    {
        return $this->catalog()->saveSupplier($actor, null, 'Supplier');
    }

    private function product(User $actor, Ingredient $ingredient, string $packageQuantity = '1000', string $brand = 'Brand'): PurchasedProduct
    {
        return $this->catalog()->saveProduct($actor, null, $ingredient->getId(), 'Product ' . $brand, $packageQuantity, Unit::Gram, $brand);
    }

    private function line(PurchasedProduct $product, string $quantity = '1', string $price = '10'): array
    {
        return ['productId' => $product->getId(), 'quantity' => $quantity, 'unitPrice' => $price];
    }

    private function balance(int $id): string
    {
        return $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$id]);
    }
}
