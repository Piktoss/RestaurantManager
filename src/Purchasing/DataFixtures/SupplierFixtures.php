<?php

declare(strict_types=1);

namespace App\Purchasing\DataFixtures;

use App\Purchasing\Entity\Supplier;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

final class SupplierFixtures extends Fixture
{
    public const SUPPLIERS = [
        'produce' => ['Les Jardins du Marché', 'commandes@jardins-marche.test', 'Zone maraîchère, Casablanca — fournisseur fictif'],
        'meat' => ['Viandes et Marées du Chef', 'commandes@viandes-marees.test', 'Quartier des grossistes, Casablanca — fournisseur fictif'],
        'dairy' => ['La Laiterie des Collines', 'commandes@laiterie-collines.test', 'Route des fermes, Benslimane — fournisseur fictif'],
        'dry_goods' => ['Épicerie du Comptoir', 'commandes@epicerie-comptoir.test', 'Zone logistique, Mohammedia — fournisseur fictif'],
    ];

    public function load(ObjectManager $manager): void
    {
        foreach (self::SUPPLIERS as $key => [$name, $email, $address]) {
            $supplier = new Supplier($name, $email, address: $address);
            $manager->persist($supplier);
            $this->addReference('supplier.'.$key, $supplier);
        }

        $manager->flush();
    }
}
