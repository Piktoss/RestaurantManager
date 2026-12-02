<?php

declare(strict_types=1);

namespace App\Stock\Service;

use App\Auth\Entity\User;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Menu\Repository\MenuRepository;
use App\Menu\Service\FoodCostService;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\DTO\ProductionPreview;
use App\Stock\DTO\ProductionReceipt;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Enum\StockMovementType;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class ProductionService
{
    public function __construct(
        private EntityManagerInterface $em,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private MenuRepository $recipes,
        private StockService $stock,
        private ClockInterface $clock,
        private FoodCostService $foodCosts,
    ) {
    }

    public function preview(User $actor, int $ingredientId, string $planned): ProductionPreview
    {
        return $this->transactions->run($actor, Capability::Production, function () use ($ingredientId, $planned): ProductionPreview {
            [$ingredient, $requirements, $ingredients] = $this->recipe($ingredientId, $planned);
            $available = [];
            $canProduce = true;
            foreach ($requirements as $id => $quantity) {
                $available[$id] = Decimal::quantity(Decimal::sub($ingredients[$id]->stockQuantity, $ingredients[$id]->reservedQuantity), false);
                $canProduce = $canProduce && Decimal::compare($available[$id], $quantity) >= 0;
            }

            return new ProductionPreview($ingredientId, Decimal::quantity($planned), $requirements, $available, $canProduce);
        });
    }

    public function confirm(User $actor, int $ingredientId, string $planned, string $actual): ProductionReceipt
    {
        return $this->transactions->run($actor, Capability::Production, function (User $freshActor) use ($ingredientId, $planned, $actual): ProductionReceipt {
            $planned = Decimal::quantity($planned);
            $actual = Decimal::quantity($actual);
            [$ingredient, $requirements, $ingredients] = $this->recipe($ingredientId, $planned);
            $this->stock->assertAvailable($requirements, $ingredients);
            $costs = [];
            foreach ($requirements as $id => $quantity) {
                if (!$this->stock->knownValuation($ingredients[$id])) {
                    throw new BusinessRuleViolation('A component has unknown stock valuation.');
                }
                $costs[$id] = $ingredients[$id]->unitCost;
            }
            $exactTotal = ProductionMath::totalCost($requirements, $costs);
            $total = Decimal::cost($exactTotal);
            if (Decimal::compare($exactTotal, '0') > 0 && Decimal::compare($total, '0') === 0) {
                throw new BusinessRuleViolation('The batch cost cannot be represented at eight decimals.');
            }
            ProductionMath::outputCost($total, $actual);
            $batch = new ProductionBatch($ingredient, $freshActor, $planned, $actual, $total, $this->clock->now()->setTimezone(new DateTimeZone('UTC')));
            $this->em->persist($batch);
            $this->em->flush();
            foreach ($requirements as $id => $quantity) {
                $this->stock->decrease($ingredients[$id], $quantity, StockMovementType::ProductionInput, $batch, 'Direct production input');
            }
            $this->stock->increase($ingredient, $actual, $total, StockMovementType::ProductionOutput, $batch, 'Actual measured production yield');
            $this->foodCosts->refreshForIngredients([$ingredientId]);

            return new ProductionReceipt($batch->getId(), $ingredientId, $planned, $actual, $batch->createdAt);
        });
    }

    /** @return array{Ingredient, array<int, string>, array<int, Ingredient>} */
    private function recipe(int $id, string $planned): array
    {
        $lines = $this->recipes->componentLines($id);
        $components = [];
        foreach ($lines as $line) {
            $components[$line->componentIngredient->getId()] = $line->quantity;
        }
        $ingredients = $this->locks->ingredients([$id, ...array_keys($components)]);
        $ingredient = $ingredients[$id];
        if ($ingredient->type !== IngredientType::Prepared || !$ingredient->isActive || trim($ingredient->recipe ?? '') === '') {
            throw new BusinessRuleViolation('Production requires an active prepared ingredient with instructions.');
        }
        if (isset($components[$id])) {
            throw new BusinessRuleViolation('A preparation cannot consume itself.');
        }

        return [$ingredient, ProductionMath::requirements($components, $planned, $ingredient->yieldQuantity ?? '0'), $ingredients];
    }
}
