<?php

declare(strict_types=1);

namespace App\Menu\Repository;

use App\Shared\DTO\Listing;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Bounded, scalar view projections; no entities or financial fields leak into operational views. */
final readonly class CatalogViewRepository
{
    public function __construct(private Connection $db)
    {
    }

    public function dishes(string $search = '', string $category = '', int $page = 1, bool $manager = false): Listing
    {
        $where = 'WHERE (:search = \'\' OR d.name ILIKE :pattern) AND (:category = \'\' OR d.category = :category)';
        $params = ['search' => $search, 'pattern' => '%'.$search.'%', 'category' => $category];
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM dish d '.$where, $params);
        $page = max(1, min($page, max(1, (int) ceil($total / 24))));
        $fields = 'd.id, d.name, d.description, d.category, d.selling_price, d.is_active, d.is_available';
        if ($manager) {
            $fields .= ', d.pricing_mode';
        }
        $rows = $this->db->fetchAllAssociative('SELECT '.$fields.' FROM dish d '.$where." ORDER BY CASE d.category WHEN 'STARTER' THEN 1 WHEN 'MAIN_COURSE' THEN 2 ELSE 3 END, d.name LIMIT 24 OFFSET ".(($page - 1) * 24), $params);

        return new Listing($rows, $total, $page);
    }

    public function dish(int $id): array
    {
        return $this->db->fetchAssociative('SELECT id, name, description, category, selling_price, pricing_mode, recipe, image, is_active, is_available FROM dish WHERE id = ?', [$id])
            ?: throw new NotFoundHttpException();
    }

    public function dishRecipe(int $id): array
    {
        return $this->db->fetchAllAssociative('SELECT di.ingredient_id, di.quantity, i.name, i.unit FROM dish_ingredient di JOIN ingredient i ON i.id = di.ingredient_id WHERE di.dish_id = ? ORDER BY i.name', [$id]);
    }

    public function ingredient(int $id, bool $manager = false): array
    {
        $fields = 'id, name, type, unit, stock_quantity, reserved_quantity, (stock_quantity - reserved_quantity)::text AS available_quantity, (stock_quantity - reserved_quantity < minimum_stock) AS is_low, minimum_stock, recipe, yield_quantity, is_active';
        if ($manager) {
            $fields .= ', unit_cost';
        }

        return $this->db->fetchAssociative('SELECT '.$fields.' FROM ingredient WHERE id = ?', [$id]) ?: throw new NotFoundHttpException();
    }

    public function ingredients(string $search = '', string $type = '', bool $low = false, int $page = 1, bool $manager = false): Listing
    {
        $where = "WHERE (:search = '' OR name ILIKE :pattern) AND (:type = '' OR type = :type)".($low ? ' AND stock_quantity - reserved_quantity < minimum_stock' : '');
        $params = ['search' => $search, 'pattern' => '%'.$search.'%', 'type' => $type];
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM ingredient '.$where, $params);
        $page = max(1, min($page, max(1, (int) ceil($total / 24))));
        $fields = 'id, name, type, unit, stock_quantity, reserved_quantity, (stock_quantity - reserved_quantity)::text AS available_quantity, (stock_quantity - reserved_quantity < minimum_stock) AS is_low, minimum_stock, is_active';
        if ($manager) {
            $fields .= ', CASE WHEN unit_cost > 0 OR EXISTS(SELECT 1 FROM stock_movement m WHERE m.ingredient_id = ingredient.id AND m.type IN (\'PURCHASE\', \'PRODUCTION_OUTPUT\')) THEN unit_cost END AS unit_cost';
        }

        return new Listing($this->db->fetchAllAssociative('SELECT '.$fields.' FROM ingredient '.$where.' ORDER BY name LIMIT 24 OFFSET '.(($page - 1) * 24), $params), $total, $page);
    }

    /** Choice values stay integer identifiers, never managed Doctrine objects. */
    public function ingredientChoices(?string $type = null): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT id, name, unit, is_active FROM ingredient'.($type === null ? '' : ' WHERE type = ?').' ORDER BY name', $type === null ? [] : [$type]);
        $choices = [];
        foreach ($rows as $row) {
            $choices[$row['name'].' · '.$row['unit'].($row['is_active'] ? '' : ' · inactif').' (#'.$row['id'].')'] = (int) $row['id'];
        }

        return $choices;
    }

    public function components(int $id): array
    {
        return $this->db->fetchAllAssociative('SELECT c.component_ingredient_id AS ingredient_id, c.quantity, i.name, i.unit FROM ingredient_component c JOIN ingredient i ON i.id = c.component_ingredient_id WHERE c.parent_ingredient_id = ? ORDER BY i.name', [$id]);
    }

    public function menus(): array
    {
        $menus = $this->db->fetchAllAssociative('SELECT id, name, description, selling_price, is_active FROM menu ORDER BY name');
        $options = $this->db->fetchAllAssociative('SELECT md.menu_id, d.id, d.name, d.category, d.is_active, d.is_available FROM menu_dish md JOIN dish d ON d.id = md.dish_id ORDER BY d.category, d.name');
        $grouped = [];
        foreach ($options as $option) {
            $grouped[$option['menu_id']][] = $option;
        }
        foreach ($menus as &$menu) {
            $menu['options'] = $grouped[$menu['id']] ?? [];
        }

        return $menus;
    }

    public function menu(int $id): array
    {
        foreach ($this->menus() as $menu) {
            if ((int) $menu['id'] === $id) {
                return $menu;
            }
        }
        throw new NotFoundHttpException();
    }

    public function dishChoices(): array
    {
        return $this->db->fetchAllAssociative("SELECT id, name, category, is_active, is_available FROM dish ORDER BY CASE category WHEN 'STARTER' THEN 1 WHEN 'MAIN_COURSE' THEN 2 ELSE 3 END, name");
    }

    public function pricingRules(): array
    {
        return $this->db->fetchAllKeyValue('SELECT category, target_margin FROM pricing_rule ORDER BY category');
    }

    /** Batch input to the existing exact calculator, with explicit unknown valuation. */
    public function costingRows(array $dishIds): array
    {
        if ($dishIds === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT di.dish_id, i.id, di.quantity,
                CASE WHEN i.unit_cost > 0 OR EXISTS(SELECT 1 FROM stock_movement m
                    WHERE m.ingredient_id = i.id AND m.type IN ('PURCHASE', 'PRODUCTION_OUTPUT'))
                    THEN i.unit_cost END AS unit_cost
            FROM dish_ingredient di JOIN ingredient i ON i.id = di.ingredient_id
            WHERE di.dish_id IN (?) ORDER BY di.dish_id, i.id
            SQL, [$dishIds], [ArrayParameterType::INTEGER]);
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['dish_id']][(int) $row['id']] = ['quantity' => $row['quantity'], 'unitCost' => $row['unit_cost']];
        }

        return $grouped;
    }
}
