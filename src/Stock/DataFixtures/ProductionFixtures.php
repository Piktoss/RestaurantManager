<?php

declare(strict_types=1);

namespace App\Stock\DataFixtures;

use App\Auth\Entity\User;
use App\Menu\DataFixtures\IngredientFixtures;
use App\Menu\Entity\Ingredient;
use App\Shared\DataFixtures\FixtureDecimal;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Entity\StockMovement;
use App\Stock\Enum\StockMovementType;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use LogicException;

final class ProductionFixtures extends Fixture implements DependentFixtureInterface
{
    public function load(ObjectManager $manager): void
    {
        foreach (IngredientFixtures::PREPARED as $key => $definition) {
            $planned = $key === 'pesto' ? '60' : $definition[3];
            $actual = $key === 'tomato_sauce' ? '4500' : $planned;
            $this->produce($manager, $key, $planned, $actual, new DateTimeImmutable('2026-12-01T07:00:00+00:00'));
            if ($key === 'tomato_sauce') {
                $this->produce($manager, $key, '2500', '2400', new DateTimeImmutable('2026-12-01T08:00:00+00:00'));
            }
        }

        $sauce = $this->getReference('ingredient.tomato_sauce', Ingredient::class);
        $sauce->stockQuantity = bcsub($sauce->stockQuantity, '200', 3);
        $manager->persist(new StockMovement(
            $sauce,
            $this->getReference('user.chef', User::class),
            StockMovementType::Waste,
            '-200',
            $sauce->unitCost,
            reason: '200 ml de sauce renversés au transfert en bac propre.',
            createdAt: new DateTimeImmutable('2026-12-01T09:00:00+00:00'),
        ));
        $manager->flush();
    }

    private function produce(
        ObjectManager $manager,
        string $key,
        string $planned,
        string $actual,
        DateTimeImmutable $at,
    ): void {
        $ingredient = $this->getReference('ingredient.'.$key, Ingredient::class);
        $chef = $this->getReference('user.chef', User::class);
        $batch = new ProductionBatch($ingredient, $chef, $planned, $actual, '0', $at);
        $manager->persist($batch);
        $totalCost = '0';

        foreach ($ingredient->getComponents() as $line) {
            $component = $line->componentIngredient;
            $quantity = FixtureDecimal::divide(bcmul($line->quantity, $planned, 20), $ingredient->yieldQuantity, 3);
            if (bccomp($quantity, '0', 3) <= 0 || bccomp($component->stockQuantity, $quantity, 3) < 0) {
                throw new LogicException('Invalid demonstration production quantity for '.$component->name);
            }

            $component->stockQuantity = bcsub($component->stockQuantity, $quantity, 3);
            $totalCost = bcadd($totalCost, bcmul($quantity, $component->unitCost, 20), 20);
            $manager->persist(new StockMovement(
                $component,
                $chef,
                StockMovementType::ProductionInput,
                bcsub('0', $quantity, 3),
                $component->unitCost,
                productionBatch: $batch,
                reason: 'Composant direct de '.$ingredient->name.'.',
                createdAt: $at,
            ));
        }

        $batch->totalCost = FixtureDecimal::round($totalCost, 8);
        $ingredient->unitCost = FixtureDecimal::weightedCost(
            $ingredient->stockQuantity,
            $ingredient->unitCost,
            $actual,
            $batch->totalCost,
        );
        $ingredient->stockQuantity = bcadd($ingredient->stockQuantity, $actual, 3);
        $manager->persist(new StockMovement(
            $ingredient,
            $chef,
            StockMovementType::ProductionOutput,
            $actual,
            FixtureDecimal::divide($batch->totalCost, $actual),
            productionBatch: $batch,
            reason: 'Rendement réel mesuré de '.$ingredient->name.'.',
            createdAt: $at,
        ));

        // Persist each batch before using its prepared output in a later batch.
        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [PurchaseStockFixtures::class];
    }
}
