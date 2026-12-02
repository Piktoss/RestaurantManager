<?php

declare(strict_types=1);

namespace App\Menu\Repository;

use App\Menu\Entity\DishIngredient;
use App\Menu\Entity\IngredientComponent;
use App\Menu\Entity\MenuDish;
use App\Menu\Entity\PricingRule;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/** Fresh recipe reads; application transactions serialize edits and stock use. */
final readonly class MenuRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** @return array<int, list<int>> */
    public function componentGraph(): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT parent_ingredient_id, component_ingredient_id FROM ingredient_component ORDER BY parent_ingredient_id, component_ingredient_id',
        );
        $graph = [];
        foreach ($rows as $row) {
            $graph[(int) $row['parent_ingredient_id']][] = (int) $row['component_ingredient_id'];
        }

        return $graph;
    }

    /** @return list<IngredientComponent> */
    public function componentLines(int $ingredientId): array
    {
        return $this->entityManager->createQuery(
            'SELECT c FROM ' . IngredientComponent::class . ' c WHERE IDENTITY(c.parentIngredient) = :id ORDER BY c.id',
        )->setParameter('id', $ingredientId)->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    /** @return list<DishIngredient> */
    public function dishLines(int $dishId): array
    {
        return $this->entityManager->createQuery(
            'SELECT r FROM ' . DishIngredient::class . ' r WHERE IDENTITY(r.dish) = :id ORDER BY r.id',
        )->setParameter('id', $dishId)->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    /** @return list<MenuDish> */
    public function menuLines(int $menuId): array
    {
        return $this->entityManager->createQuery(
            'SELECT o FROM ' . MenuDish::class . ' o WHERE IDENTITY(o.menu) = :id ORDER BY o.id',
        )->setParameter('id', $menuId)->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    /** @return array<int, string> Dish identifier to current category. */
    public function menuOptionCategories(int $menuId): array
    {
        return $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT d.id, d.category FROM menu_dish md JOIN dish d ON d.id = md.dish_id WHERE md.menu_id = ? ORDER BY d.id',
            [$menuId],
        );
    }

    public function isMenuOption(int $dishId): bool
    {
        return (bool) $this->entityManager->getConnection()->fetchOne('SELECT EXISTS(SELECT 1 FROM menu_dish WHERE dish_id = ?)', [$dishId]);
    }

    public function pricingRule(string $category): ?PricingRule
    {
        return $this->entityManager->createQuery('SELECT p FROM ' . PricingRule::class . ' p WHERE p.category = :category')
            ->setParameter('category', $category)->setHint(Query::HINT_REFRESH, true)->getOneOrNullResult();
    }

    /** @return array<int, array{quantity: string, unitCost: string}> */
    public function costRows(int $dishId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT i.id, di.quantity, i.unit_cost FROM dish_ingredient di JOIN ingredient i ON i.id = di.ingredient_id WHERE di.dish_id = ? ORDER BY i.id',
            [$dishId],
        );
        $ingredients = [];
        foreach ($rows as $row) {
            $ingredients[(int) $row['id']] = ['quantity' => $row['quantity'], 'unitCost' => $row['unit_cost']];
        }

        return $ingredients;
    }

    /** @param list<int> $ingredientIds @return list<int> */
    public function dishIdsForIngredients(array $ingredientIds): array
    {
        if ($ingredientIds === []) {
            return [];
        }
        foreach ($ingredientIds as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new \InvalidArgumentException('Persisted ingredient identifiers are required.');
            }
        }
        $placeholders = implode(', ', array_fill(0, count($ingredientIds), '?'));

        return array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT dish_id FROM dish_ingredient WHERE ingredient_id IN (' . $placeholders . ') ORDER BY dish_id',
            array_values($ingredientIds),
        ));
    }

    /** @return list<int> */
    public function allDishIds(): array
    {
        return array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM dish ORDER BY id'));
    }

    /** @return list<int> */
    public function automaticDishIds(string $category): array
    {
        return array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM dish WHERE category = ? AND pricing_mode = 'AUTOMATIC' ORDER BY id", [$category],
        ));
    }
}
