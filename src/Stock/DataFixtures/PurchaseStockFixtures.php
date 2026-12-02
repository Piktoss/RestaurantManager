<?php

declare(strict_types=1);

namespace App\Stock\DataFixtures;

use App\Auth\DataFixtures\UserFixtures;
use App\Auth\Entity\User;
use App\Menu\DataFixtures\IngredientFixtures;
use App\Purchasing\DataFixtures\PurchasedProductFixtures;
use App\Purchasing\DataFixtures\PurchaseFixtures;
use App\Purchasing\Entity\PurchaseItem;
use App\Shared\DataFixtures\FixtureDecimal;
use App\Stock\Entity\StockMovement;
use App\Stock\Enum\StockMovementType;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

final class PurchaseStockFixtures extends Fixture implements DependentFixtureInterface
{
    public function load(ObjectManager $manager): void
    {
        foreach (array_keys(IngredientFixtures::RAW) as $key) {
            $this->receive($manager, 'purchase_item.'.$key);
        }

        foreach (array_keys(PurchasedProductFixtures::ALTERNATIVES) as $key) {
            $this->receive($manager, 'purchase_item.alternative.'.$key);
        }

        $manager->flush();
    }

    private function receive(ObjectManager $manager, string $reference): void
    {
        $item = $this->getReference($reference, PurchaseItem::class);
        $ingredient = $item->product->ingredient;
        $quantity = bcmul($item->quantity, $item->packageQuantitySnapshot, 3);
        $value = bcmul($item->quantity, $item->unitPrice, 20);
        $ingredient->unitCost = FixtureDecimal::weightedCost(
            $ingredient->stockQuantity,
            $ingredient->unitCost,
            $quantity,
            $value,
        );
        // Plan 01 triggers derive dish availability; they do not post stock movements.
        $ingredient->stockQuantity = bcadd($ingredient->stockQuantity, $quantity, 3);
        $manager->persist(new StockMovement(
            $ingredient,
            $this->getReference('user.manager', User::class),
            StockMovementType::Purchase,
            $quantity,
            FixtureDecimal::divide($item->unitPrice, $item->packageQuantitySnapshot),
            purchaseItem: $item,
            reason: 'Réception du colis fournisseur — stock initial de démonstration.',
            createdAt: $item->purchase->receivedAt,
        ));
    }

    public function getDependencies(): array
    {
        return [UserFixtures::class, PurchaseFixtures::class];
    }
}
