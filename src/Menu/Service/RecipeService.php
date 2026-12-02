<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Entity\DishIngredient;
use App\Menu\Entity\Ingredient;
use App\Menu\Entity\IngredientComponent;
use App\Menu\Entity\PricingRule;
use App\Menu\Enum\IngredientType;
use App\Menu\Enum\PricingMode;
use App\Menu\Repository\MenuRepository;
use App\Shared\Enum\Capability;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class RecipeService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private MenuRepository $recipes,
        private RecipeGraph $graph,
        private ClockInterface $clock,
        private FoodCostService $foodCosts,
    ) {
    }

    /** @param array<int, string> $components Canonical quantity by component identifier. */
    public function createIngredient(User $actor, string $name, IngredientType $type, Unit $unit, ?string $recipe = null, ?string $yieldQuantity = null, array $components = []): Ingredient
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($name, $type, $unit, $recipe, $yieldQuantity, $components): Ingredient {
            if ($type === IngredientType::Raw && ($recipe !== null || $yieldQuantity !== null || $components !== [])) {
                throw new BusinessRuleViolation('Raw ingredients cannot have a production recipe or yield.');
            }
            $quantities = $this->quantities($components);
            $ingredients = $this->locks->ingredients(array_keys($quantities));
            $this->assertActiveIngredients($ingredients);
            if ($type === IngredientType::Prepared) {
                $recipe = $this->instructions($recipe);
                $yieldQuantity = Decimal::quantity($yieldQuantity ?? '0');
                if ($quantities === []) {
                    throw new BusinessRuleViolation('Prepared ingredients require direct components.');
                }
                $this->graph->assertAcyclic($this->recipes->componentGraph());
            }
            $ingredient = new Ingredient($this->name($name), $type, $unit, recipe: $recipe, yieldQuantity: $yieldQuantity);
            $this->entityManager->persist($ingredient);
            foreach ($quantities as $id => $quantity) {
                $this->entityManager->persist(new IngredientComponent($ingredient, $ingredients[$id], $quantity));
            }

            return $ingredient;
        });
    }

    /** @param array<int, string> $components */
    public function setPreparedRecipe(User $actor, int $id, string $instructions, string $yield, array $components): Ingredient
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($id, $instructions, $yield, $components): Ingredient {
            $quantities = $this->quantities($components);
            if ($quantities === []) {
                throw new BusinessRuleViolation('Prepared ingredients require direct components.');
            }
            $ingredients = $this->locks->ingredients([$id, ...array_keys($quantities)]);
            $parent = $ingredients[$id];
            if ($parent->type !== IngredientType::Prepared) {
                throw new BusinessRuleViolation('Only prepared ingredients can have a production recipe.');
            }
            $this->graph->assertReplacement($this->recipes->componentGraph(), $id, array_keys($quantities));
            $existing = $this->recipes->componentLines($id);
            $retained = [];
            foreach ($existing as $line) {
                $retained[$line->componentIngredient->getId()] = true;
            }
            foreach ($quantities as $componentId => $quantity) {
                if (!$ingredients[$componentId]->isActive && !isset($retained[$componentId])) {
                    throw new BusinessRuleViolation('Inactive ingredients cannot be added to a recipe.');
                }
            }
            $parent->recipe = $this->instructions($instructions);
            $parent->yieldQuantity = Decimal::quantity($yield);
            foreach ($existing as $line) {
                $componentId = $line->componentIngredient->getId();
                if (isset($quantities[$componentId])) {
                    $line->quantity = $quantities[$componentId];
                    unset($quantities[$componentId]);
                } else {
                    $parent->getComponents()->removeElement($line);
                    $this->entityManager->remove($line);
                }
            }
            foreach ($quantities as $componentId => $quantity) {
                $this->entityManager->persist(new IngredientComponent($parent, $ingredients[$componentId], $quantity));
            }

            return $parent;
        });
    }

    public function updateIngredient(User $actor, int $id, string $name, string $minimumStock, bool $active): Ingredient
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($id, $name, $minimumStock, $active): Ingredient {
            $ingredient = $this->locks->get(Ingredient::class, $id);
            $ingredient->name = $this->name($name);
            $ingredient->minimumStock = Decimal::quantity($minimumStock, false);
            $ingredient->isActive = $active;

            return $ingredient;
        });
    }

    /** @param array<int, string> $ingredients */
    public function createDish(User $actor, string $name, string $category, string $price, PricingMode $mode = PricingMode::Manual, ?string $recipe = null, array $ingredients = [], bool $active = false): Dish
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($name, $category, $price, $mode, $recipe, $ingredients, $active): Dish {
            MenuService::assertCategory($category);
            $quantities = $this->quantities($ingredients);
            $locked = $this->locks->ingredients(array_keys($quantities));
            $this->assertActiveIngredients($locked);
            $this->assertDishRecipe($recipe, $quantities, $active);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $dish = new Dish(
                $this->name($name), $category, Decimal::money($price), '0.00000000', $mode,
                recipe: $this->optionalInstructions($recipe), isActive: $active, createdAt: $now, updatedAt: $now,
            );
            $this->entityManager->persist($dish);
            foreach ($quantities as $id => $quantity) {
                $this->entityManager->persist(new DishIngredient($dish, $locked[$id], $quantity));
            }
            $this->flushDish($dish);

            return $dish;
        });
    }

    /** @param array<int, string> $ingredients */
    public function setDishRecipe(User $actor, int $id, string $instructions, array $ingredients): Dish
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($id, $instructions, $ingredients): Dish {
            $dish = $this->locks->get(Dish::class, $id);
            $quantities = $this->quantities($ingredients);
            $locked = $this->locks->ingredients(array_keys($quantities));
            $existing = $this->recipes->dishLines($id);
            $retained = [];
            foreach ($existing as $line) {
                $retained[$line->ingredient->getId()] = true;
            }
            foreach ($quantities as $ingredientId => $quantity) {
                if (!$locked[$ingredientId]->isActive && !isset($retained[$ingredientId])) {
                    throw new BusinessRuleViolation('Inactive ingredients cannot be added to a recipe.');
                }
            }
            $this->assertDishRecipe($instructions, $quantities, $dish->isActive);
            $dish->recipe = $this->optionalInstructions($instructions);
            $dish->updatedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            foreach ($existing as $line) {
                $ingredientId = $line->ingredient->getId();
                if (isset($quantities[$ingredientId])) {
                    $line->quantity = $quantities[$ingredientId];
                    unset($quantities[$ingredientId]);
                } else {
                    $dish->getIngredients()->removeElement($line);
                    $this->entityManager->remove($line);
                }
            }
            foreach ($quantities as $ingredientId => $quantity) {
                $this->entityManager->persist(new DishIngredient($dish, $locked[$ingredientId], $quantity));
            }
            $this->flushDish($dish);

            return $dish;
        });
    }

    public function setDishActive(User $actor, int $id, bool $active): Dish
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($id, $active): Dish {
            $dish = $this->locks->get(Dish::class, $id);
            $this->assertDishRecipe($dish->recipe, $this->recipes->dishLines($id), $active);
            $dish->isActive = $active;
            $dish->updatedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return $dish;
        });
    }

    public function updateDish(User $actor, int $id, string $name, string $category, ?string $description = null, ?string $image = null): Dish
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($id, $name, $category, $description, $image): Dish {
            $dish = $this->locks->get(Dish::class, $id);
            MenuService::assertCategory($category);
            if ($category !== $dish->category && $this->recipes->isMenuOption($id)) {
                throw new BusinessRuleViolation('Remove the dish from menus before changing its category.');
            }
            if ($image !== null && mb_strlen($image) > 255) {
                throw new BusinessRuleViolation('The image reference exceeds 255 characters.');
            }
            $dish->name = $this->name($name);
            $dish->category = $category;
            $dish->description = $description;
            $dish->image = $image;
            $dish->updatedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return $dish;
        });
    }

    public function setPricingRule(User $actor, string $category, string $targetMargin): PricingRule
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($category, $targetMargin): PricingRule {
            MenuService::assertCategory($category);
            $margin = Decimal::storage(Decimal::nonNegative($targetMargin), 7, 4);
            if (Decimal::compare($margin, '100') >= 0) {
                throw new BusinessRuleViolation('Target food margin must be below 100 percent.');
            }
            $rule = $this->recipes->pricingRule($category);
            if ($rule === null) {
                $rule = new PricingRule($category, $margin);
                $this->entityManager->persist($rule);
            } else {
                $rule->targetMargin = $margin;
            }

            return $rule;
        });
    }

    /** Production recipe read contract deliberately excludes stock valuation and financial fields. */
    public function productionRecipe(User $actor, int $id): array
    {
        return $this->transactions->run($actor, Capability::Production, function () use ($id): array {
            $ingredient = $this->locks->get(Ingredient::class, $id);
            if ($ingredient->type !== IngredientType::Prepared) {
                throw new BusinessRuleViolation('Only prepared ingredients have a production recipe.');
            }
            $components = [];
            foreach ($this->recipes->componentLines($id) as $line) {
                $component = $line->componentIngredient;
                $components[] = ['id' => $component->getId(), 'name' => $component->name, 'unit' => $component->unit->value, 'quantity' => $line->quantity];
            }

            return ['id' => $id, 'name' => $ingredient->name, 'unit' => $ingredient->unit->value, 'instructions' => $ingredient->recipe, 'yieldQuantity' => $ingredient->yieldQuantity, 'components' => $components];
        });
    }

    /** @return array<int, string> */
    private function quantities(array $lines): array
    {
        $quantities = [];
        foreach ($lines as $id => $quantity) {
            if (!is_int($id) || $id <= 0 || !is_string($quantity)) {
                throw new BusinessRuleViolation('Recipe lines require ingredient identifiers and decimal-string quantities.');
            }
            $quantities[$id] = Decimal::quantity($quantity);
        }
        ksort($quantities, SORT_NUMERIC);

        return $quantities;
    }

    /** @param array<int, Ingredient> $ingredients */
    private function assertActiveIngredients(array $ingredients): void
    {
        foreach ($ingredients as $ingredient) {
            if (!$ingredient->isActive) {
                throw new BusinessRuleViolation('Inactive ingredients cannot be added to a recipe.');
            }
        }
    }

    private function assertDishRecipe(?string $instructions, array $lines, bool $active): void
    {
        if ($active && ($this->optionalInstructions($instructions) === null || $lines === [])) {
            throw new BusinessRuleViolation('An active dish requires instructions and direct ingredient quantities.');
        }
    }

    private function instructions(?string $instructions): string
    {
        return $this->optionalInstructions($instructions) ?? throw new BusinessRuleViolation('Production instructions are required.');
    }

    private function optionalInstructions(?string $instructions): ?string
    {
        $instructions = $instructions === null ? '' : trim($instructions);

        return $instructions === '' ? null : $instructions;
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new BusinessRuleViolation('A name of at most 255 characters is required.');
        }

        return $name;
    }

    private function flushDish(Dish $dish): void
    {
        $this->entityManager->flush();
        $this->entityManager->refresh($dish);
        $this->foodCosts->refreshDish($dish->getId());
    }
}
