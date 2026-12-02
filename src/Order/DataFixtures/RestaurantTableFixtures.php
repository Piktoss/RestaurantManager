<?php

declare(strict_types=1);

namespace App\Order\DataFixtures;

use App\Order\Entity\RestaurantTable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

final class RestaurantTableFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        for ($number = 1; $number <= 15; ++$number) {
            $table = new RestaurantTable($number, 4);
            $manager->persist($table);
            $this->addReference('table.'.$number, $table);
        }

        $manager->flush();
    }
}
