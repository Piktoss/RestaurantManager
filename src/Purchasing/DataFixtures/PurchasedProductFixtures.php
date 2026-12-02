<?php

declare(strict_types=1);

namespace App\Purchasing\DataFixtures;

use App\Menu\DataFixtures\IngredientFixtures;
use App\Menu\Entity\Ingredient;
use App\Purchasing\Entity\PurchasedProduct;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

final class PurchasedProductFixtures extends Fixture implements DependentFixtureInterface
{
    /** Alternative package quantity, MAD/package, package count. */
    public const ALTERNATIVES = [
        'tomato' => ['5000', '50.00', '1'],
        'flour' => ['1000', '9.00', '5'],
        'milk' => ['5000', '40.00', '1'],
    ];

    public function load(ObjectManager $manager): void
    {
        foreach (IngredientFixtures::RAW as $key => [$name, $unit, , , $packageQuantity]) {
            $product = new PurchasedProduct(
                $this->getReference('ingredient.'.$key, Ingredient::class),
                $name.' — colis '.$packageQuantity.' '.$unit->value,
                $packageQuantity,
                brand: 'Sélection du marché (fictive)',
            );
            $manager->persist($product);
            $this->addReference('product.'.$key, $product);
        }

        foreach (self::ALTERNATIVES as $key => [$packageQuantity]) {
            [$name, $unit] = IngredientFixtures::RAW[$key];
            $product = new PurchasedProduct(
                $this->getReference('ingredient.'.$key, Ingredient::class),
                $name.' — format alternatif '.$packageQuantity.' '.$unit->value,
                $packageQuantity,
                brand: 'Comptoir professionnel (fictif)',
            );
            $manager->persist($product);
            $this->addReference('product.alternative.'.$key, $product);
        }

        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [IngredientFixtures::class];
    }
}
