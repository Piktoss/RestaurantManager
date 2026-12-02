<?php

declare(strict_types=1);

namespace App\Menu\DataFixtures;

use App\Menu\Entity\PricingRule;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

final class PricingRuleFixtures extends Fixture
{
    // Categories are strings in Plan 01; there is no category enum.
    public const MARGINS = ['STARTER' => '65', 'MAIN_COURSE' => '60', 'DESSERT' => '70'];

    public function load(ObjectManager $manager): void
    {
        foreach (self::MARGINS as $category => $margin) {
            $rule = new PricingRule($category, $margin);
            $manager->persist($rule);
            $this->addReference('pricing.'.$category, $rule);
        }

        $manager->flush();
    }
}
