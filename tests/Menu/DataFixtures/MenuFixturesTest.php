<?php

declare(strict_types=1);

namespace App\Tests\Menu\DataFixtures;

use App\Menu\DataFixtures\DishFixtures;
use App\Tests\Shared\DataFixtures\FixtureDatabaseTestCase;

final class MenuFixturesTest extends FixtureDatabaseTestCase
{
    public function testCatalogCountsAndRecipeIntegrity(): void
    {
        self::assertSame(['PREPARED' => 8, 'RAW' => 42], array_map('intval', $this->database->fetchAllKeyValue('SELECT type, count(*) FROM ingredient GROUP BY type ORDER BY type')));
        self::assertSame(['DESSERT' => 4, 'MAIN_COURSE' => 10, 'STARTER' => 6], array_map('intval', $this->database->fetchAllKeyValue('SELECT category, count(*) FROM dish GROUP BY category ORDER BY category')));
        self::assertSame(['DESSERT' => '70.0000', 'MAIN_COURSE' => '60.0000', 'STARTER' => '65.0000'], $this->database->fetchAllKeyValue('SELECT category, target_margin FROM pricing_rule ORDER BY category'));
        self::assertSame(39, (int) $this->database->fetchOne('SELECT count(*) FROM ingredient_component'));
        self::assertSame(95, (int) $this->database->fetchOne('SELECT count(*) FROM dish_ingredient'));
        $this->assertNoRows(<<<'SQL'
            SELECT * FROM ingredient WHERE unit NOT IN ('g', 'ml', 'piece')
                OR (type = 'RAW' AND (recipe IS NOT NULL OR yield_quantity IS NOT NULL))
                OR (type = 'PREPARED' AND (recipe IS NULL OR recipe = '' OR yield_quantity IS NULL OR yield_quantity <= 0))
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT p.name FROM ingredient p LEFT JOIN ingredient_component c ON c.parent_ingredient_id = p.id
            WHERE p.type = 'PREPARED' GROUP BY p.id HAVING count(c.id) = 0
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT c.id FROM ingredient_component c JOIN ingredient p ON p.id = c.parent_ingredient_id
            WHERE p.type <> 'PREPARED' OR c.quantity <= 0
            SQL);
        $this->assertNoRows('SELECT parent_ingredient_id, component_ingredient_id FROM ingredient_component GROUP BY 1, 2 HAVING count(*) > 1');
        $this->assertNoRows('SELECT dish_id, ingredient_id FROM dish_ingredient GROUP BY 1, 2 HAVING count(*) > 1');
        $this->assertNoRows(<<<'SQL'
            WITH RECURSIVE paths AS (
                SELECT parent_ingredient_id AS start, component_ingredient_id AS node, ARRAY[parent_ingredient_id] AS visited, false AS cycle
                FROM ingredient_component
                UNION ALL
                SELECT p.start, c.component_ingredient_id, p.visited || p.node, c.component_ingredient_id = ANY(p.visited || p.node)
                FROM paths p JOIN ingredient_component c ON c.parent_ingredient_id = p.node WHERE NOT p.cycle
            ) SELECT * FROM paths WHERE cycle
            SQL);
        $this->assertNoRows("SELECT d.name FROM dish d LEFT JOIN dish_ingredient di ON di.dish_id = d.id GROUP BY d.id HAVING count(di.id) = 0 OR min(di.quantity) <= 0");
        $this->assertNoRows("SELECT name FROM dish WHERE description IS NULL OR recipe IS NULL OR image IS NOT NULL");
    }

    public function testCostsAutomaticPricesAndManualOverrides(): void
    {
        $this->assertNoRows(<<<'SQL'
            SELECT d.name FROM dish d JOIN dish_ingredient di ON di.dish_id = d.id JOIN ingredient i ON i.id = di.ingredient_id
            GROUP BY d.id HAVING d.cost <> round(sum(di.quantity * i.unit_cost), 8)
            SQL);
        $this->assertNoRows(<<<'SQL'
            SELECT d.name FROM dish d JOIN pricing_rule p ON p.category = d.category
            WHERE d.pricing_mode = 'AUTOMATIC' AND d.selling_price <> round(d.cost / (1 - p.target_margin / 100), 2)
            SQL);
        foreach (DishFixtures::DISHES as [$name, , $manualPrice]) {
            if ($manualPrice !== null) {
                self::assertSame($manualPrice, $this->database->fetchOne('SELECT selling_price FROM dish WHERE name = ?', [$name]));
                self::assertSame('MANUAL', $this->database->fetchOne('SELECT pricing_mode FROM dish WHERE name = ?', [$name]));
            }
        }
    }

    public function testMenusAndInitialAvailability(): void
    {
        self::assertSame(3, (int) $this->database->fetchOne('SELECT count(*) FROM menu WHERE is_active AND selling_price > 0'));
        self::assertSame(18, (int) $this->database->fetchOne('SELECT count(*) FROM menu_dish'));
        $this->assertNoRows(<<<'SQL'
            SELECT m.name FROM menu m LEFT JOIN menu_dish md ON md.menu_id = m.id LEFT JOIN dish d ON d.id = md.dish_id
            GROUP BY m.id HAVING count(DISTINCT d.category) <> 3
                OR count(*) FILTER (WHERE d.category = 'STARTER') < 2
                OR count(*) FILTER (WHERE d.category = 'MAIN_COURSE') < 2
                OR count(*) FILTER (WHERE d.category = 'DESSERT') < 2
            SQL);
        self::assertGreaterThanOrEqual(1, (int) $this->database->fetchOne(<<<'SQL'
            SELECT count(*) FROM (SELECT md.menu_id FROM menu_dish md JOIN dish d ON d.id = md.dish_id
            GROUP BY md.menu_id HAVING bool_and(d.is_active AND d.is_available)) available_menus
            SQL));
        self::assertSame(18, (int) $this->database->fetchOne('SELECT count(*) FROM dish WHERE is_available'));
        self::assertSame(2, (int) $this->database->fetchOne('SELECT count(*) FROM dish WHERE NOT is_available AND is_active'));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT count(*) FROM dish WHERE NOT is_active AND is_available'));
        $this->assertNoRows(<<<'SQL'
            SELECT d.name FROM dish d WHERE d.is_available IS DISTINCT FROM (
                EXISTS (SELECT 1 FROM dish_ingredient di WHERE di.dish_id = d.id)
                AND NOT EXISTS (SELECT 1 FROM dish_ingredient di JOIN ingredient i ON i.id = di.ingredient_id
                    WHERE di.dish_id = d.id AND i.stock_quantity - i.reserved_quantity < di.quantity))
            SQL);
    }

    public function testTriggersRespondToReservationsReplenishmentAndRecipeChanges(): void
    {
        $dishId = (int) $this->database->fetchOne("SELECT id FROM dish WHERE name = 'Pizza Margherita'");
        $doughId = (int) $this->database->fetchOne("SELECT id FROM ingredient WHERE name = 'Pâte à pizza'");
        $this->database->executeStatement('UPDATE ingredient SET reserved_quantity = stock_quantity WHERE id = ?', [$doughId]);
        self::assertFalse($this->database->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dishId]));
        $this->database->executeStatement('UPDATE ingredient SET reserved_quantity = 0 WHERE id = ?', [$doughId]);
        self::assertTrue($this->database->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dishId]));
        $this->database->executeStatement('UPDATE dish_ingredient SET quantity = 5001 WHERE dish_id = ? AND ingredient_id = ?', [$dishId, $doughId]);
        self::assertFalse($this->database->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dishId]));
        $this->database->executeStatement('UPDATE dish_ingredient SET quantity = 250 WHERE dish_id = ? AND ingredient_id = ?', [$dishId, $doughId]);
        // Prepared availability is physical: exhausting raw flour does not consume prepared dough again.
        $this->database->executeStatement("UPDATE ingredient SET stock_quantity = 0 WHERE name = 'Farine de blé'");
        self::assertTrue($this->database->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dishId]));
        $this->database->executeStatement("UPDATE ingredient SET stock_quantity = 180 WHERE name = 'Filet de poisson blanc'");
        self::assertTrue($this->database->fetchOne("SELECT is_available FROM dish WHERE name = 'Poisson blanc au citron'"));
        // Manager-inactive remains inactive through both a shortage and replenishment.
        $this->database->executeStatement("UPDATE ingredient SET stock_quantity = 0 WHERE name = 'Riz rond'");
        self::assertSame(['is_active' => false, 'is_available' => false], $this->database->fetchAssociative("SELECT is_active, is_available FROM dish WHERE name = 'Risotto aux courgettes'"));
        $this->database->executeStatement("UPDATE ingredient SET stock_quantity = 10000 WHERE name = 'Riz rond'");
        self::assertSame(['is_active' => false, 'is_available' => true], $this->database->fetchAssociative("SELECT is_active, is_available FROM dish WHERE name = 'Risotto aux courgettes'"));
    }
}
