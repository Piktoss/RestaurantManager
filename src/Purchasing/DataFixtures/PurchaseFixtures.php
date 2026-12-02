<?php

declare(strict_types=1);

namespace App\Purchasing\DataFixtures;

use App\Menu\DataFixtures\IngredientFixtures;
use App\Purchasing\Entity\Purchase;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\PurchaseItem;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Enum\PurchaseStatus;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

final class PurchaseFixtures extends Fixture implements DependentFixtureInterface
{
    public function load(ObjectManager $manager): void
    {
        foreach (SupplierFixtures::SUPPLIERS as $supplierKey => $definition) {
            $purchase = new Purchase(
                'DEMO-20261130-'.strtoupper($supplierKey),
                $this->getReference('supplier.'.$supplierKey, Supplier::class),
                PurchaseStatus::Received,
                new DateTimeImmutable('2026-11-29T14:00:00+00:00'),
                new DateTimeImmutable('2026-11-30T06:00:00+00:00'),
            );
            $manager->persist($purchase);
            $this->addReference('purchase.'.$supplierKey, $purchase);

            foreach (IngredientFixtures::RAW as $key => [, , , $supplier, $packageQuantity, $price, $count]) {
                if ($supplier !== $supplierKey) {
                    continue;
                }

                $item = new PurchaseItem(
                    $purchase,
                    $this->getReference('product.'.$key, PurchasedProduct::class),
                    $count,
                    $packageQuantity,
                    $price,
                );
                $manager->persist($item);
                $this->addReference('purchase_item.'.$key, $item);
            }
        }

        foreach (PurchasedProductFixtures::ALTERNATIVES as $key => [$packageQuantity, $price, $count]) {
            $supplierKey = IngredientFixtures::RAW[$key][3];
            $purchase = new Purchase(
                'DEMO-20261130-ALT-'.strtoupper($key),
                $this->getReference('supplier.'.$supplierKey, Supplier::class),
                PurchaseStatus::Received,
                new DateTimeImmutable('2026-11-29T15:00:00+00:00'),
                new DateTimeImmutable('2026-11-30T08:00:00+00:00'),
            );
            $manager->persist($purchase);
            $item = new PurchaseItem(
                $purchase,
                $this->getReference('product.alternative.'.$key, PurchasedProduct::class),
                $count,
                $packageQuantity,
                $price,
            );
            $manager->persist($item);
            $this->addReference('purchase_item.alternative.'.$key, $item);
        }

        // Ordered fish does not replenish the deliberately short physical stock.
        $pending = new Purchase(
            'DEMO-20261202-FISH-PENDING',
            $this->getReference('supplier.meat', Supplier::class),
            PurchaseStatus::Ordered,
            new DateTimeImmutable('2026-12-02T06:00:00+00:00'),
        );
        $manager->persist($pending);
        $manager->persist(new PurchaseItem(
            $pending,
            $this->getReference('product.fish', PurchasedProduct::class),
            '50',
            '100',
            '12.00',
        ));
        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [SupplierFixtures::class, PurchasedProductFixtures::class];
    }
}
