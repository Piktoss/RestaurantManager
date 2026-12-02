<?php

declare(strict_types=1);

namespace App\Menu\DataFixtures;

use App\Menu\Entity\Dish;
use App\Menu\Entity\Menu;
use App\Menu\Entity\MenuDish;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

final class MenuFixtures extends Fixture implements DependentFixtureInterface
{
    public const MENUS = [
        'market' => [
            'Menu du marché', '105.00',
            'Une entrée, un plat et un dessert au choix parmi les propositions du marché.',
            ['moroccan_salad', 'carrot_soup', 'roast_chicken', 'vegetable_couscous', 'apple_crumble', 'orange_verrine'],
        ],
        'italian' => [
            'Escapade italienne', '115.00',
            'Une entrée, un plat et un dessert au choix, autour des préparations maison du chef.',
            ['aubergine_gratin', 'bruschetta', 'margherita', 'lasagna', 'chocolate_fondant', 'orange_verrine'],
        ],
        'signature' => [
            'Menu signature', '145.00',
            'Une entrée, un plat et un dessert au choix. Les propositions dépendent du stock disponible.',
            ['green_salad', 'chickpea_salad', 'grilled_beef', 'lemon_fish', 'chocolate_fondant', 'semolina_cake'],
        ],
    ];

    public function load(ObjectManager $manager): void
    {
        foreach (self::MENUS as $key => [$name, $price, $description, $dishKeys]) {
            $menu = new Menu($name, $price, $description);
            $manager->persist($menu);
            $this->addReference('menu.'.$key, $menu);
            foreach ($dishKeys as $dishKey) {
                $manager->persist(new MenuDish($menu, $this->getReference('dish.'.$dishKey, Dish::class)));
            }
        }

        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [DishFixtures::class];
    }
}
