<?php

declare(strict_types=1);

namespace App\Tests\Menu\Integration;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Menu\Entity\Dish;
use App\Menu\Entity\DishIngredient;
use App\Menu\Entity\Ingredient;
use App\Menu\Entity\Menu;
use App\Menu\Enum\IngredientType;
use App\Menu\Enum\PricingMode;
use App\Menu\Service\MenuService;
use App\Menu\Service\RecipeService;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderedMenu;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Shared\Enum\Capability;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\EntityLock;
use App\Tests\Shared\Support\BusinessTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class RecipeManagementTest extends BusinessTestCase
{
    public function testRawAndNestedPreparedIngredientsHaveValidatedDefinitionsWithoutStockMutation(): void
    {
        $actor = $this->staff();
        $raw = $this->recipes()->createIngredient($actor, ' Tomates ', IngredientType::Raw, Unit::Gram);
        $sauce = $this->recipes()->createIngredient($actor, 'Sauce', IngredientType::Prepared, Unit::Millilitre, 'Cuire.', '1000', [$raw->getId() => '1500']);
        $nested = $this->recipes()->createIngredient($actor, 'Sauce réduite', IngredientType::Prepared, Unit::Millilitre, 'Réduire la sauce stockée.', '500', [$sauce->getId() => '800']);
        self::assertSame('Tomates', $this->db()->fetchOne('SELECT name FROM ingredient WHERE id = ?', [$raw->getId()]));
        self::assertSame('500.000', $nested->yieldQuantity);
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient_component'));
        self::assertSame('0.000', $this->db()->fetchOne('SELECT sum(stock_quantity) FROM ingredient'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stock_movement'));
    }

    #[DataProvider('invalidRawDefinitions')]
    public function testRawIngredientsCannotHavePreparationFields(?string $instructions, ?string $yield, array $components): void
    {
        $actor = $this->staff();
        $this->expectException(BusinessRuleViolation::class);
        $this->recipes()->createIngredient($actor, 'Raw', IngredientType::Raw, Unit::Gram, $instructions, $yield, $components);
    }

    public static function invalidRawDefinitions(): iterable
    {
        yield ['Instructions', null, []];
        yield ['', null, []];
        yield [null, '1', []];
        yield [null, null, [1 => '1']];
    }

    #[DataProvider('invalidPreparedDefinitions')]
    public function testPreparedIngredientsRequireInstructionsYieldAndComponents(?string $instructions, ?string $yield, bool $includeComponent): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        try {
            $this->recipes()->createIngredient($actor, 'Invalid', IngredientType::Prepared, Unit::Gram, $instructions, $yield, $includeComponent ? [$raw->getId() => '1'] : []);
            self::fail('Incomplete production definitions must be rejected.');
        } catch (BusinessRuleViolation|\InvalidArgumentException) {
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient'));
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient_component'));
        }
    }

    public static function invalidPreparedDefinitions(): iterable
    {
        yield [null, '1', true];
        yield ['  ', '1', true];
        yield ['Cook', '0', true];
        yield ['Cook', '-1', true];
        yield ['Cook', null, true];
        yield ['Cook', '1', false];
    }

    public function testIndirectAndSelfCyclesRollBackRecipeAndPreserveExistingAssociation(): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        $first = $this->recipes()->createIngredient($actor, 'First', IngredientType::Prepared, Unit::Gram, 'Original.', '100', [$raw->getId() => '100']);
        $second = $this->recipes()->createIngredient($actor, 'Second', IngredientType::Prepared, Unit::Gram, 'Nested.', '100', [$first->getId() => '100']);
        foreach ([$first->getId(), $second->getId()] as $cycleId) {
            try {
                $this->recipes()->setPreparedRecipe($actor, $first->getId(), 'Invalid edit.', '200', [$cycleId => '100']);
                self::fail('A cycle must be rejected.');
            } catch (BusinessRuleViolation $error) {
                self::assertStringContainsString('cycle', $error->getMessage());
                self::assertSame('Original.', $this->db()->fetchOne('SELECT recipe FROM ingredient WHERE id = ?', [$first->getId()]));
                self::assertSame($raw->getId(), (int) $this->db()->fetchOne('SELECT component_ingredient_id FROM ingredient_component WHERE parent_ingredient_id = ?', [$first->getId()]));
            }
        }
    }

    public function testRecipeReconciliationKeepsAssociationIdentifiersAndRejectsRawRecipeEdits(): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        $prepared = $this->recipes()->createIngredient($actor, 'Prepared', IngredientType::Prepared, Unit::Gram, 'Cook.', '100', [$raw->getId() => '100']);
        $lineId = $this->db()->fetchOne('SELECT id FROM ingredient_component');
        $this->recipes()->setPreparedRecipe($actor, $prepared->getId(), 'New instructions.', '90', [$raw->getId() => '120']);
        self::assertSame($lineId, $this->db()->fetchOne('SELECT id FROM ingredient_component'));
        self::assertSame('120.000', $this->db()->fetchOne('SELECT quantity FROM ingredient_component'));
        $this->expectException(BusinessRuleViolation::class);
        $this->recipes()->setPreparedRecipe($actor, $raw->getId(), 'Invalid.', '1', [$prepared->getId() => '1']);
    }

    #[DataProvider('invalidRecipeQuantities')]
    public function testEveryDishRecipeQuantityMustBePositiveAndExact(mixed $quantity): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        try {
            $this->recipes()->createDish($actor, 'Dish', 'STARTER', '10', ingredients: [$raw->getId() => $quantity]);
            self::fail('Invalid recipe quantity must be rejected.');
        } catch (BusinessRuleViolation|\InvalidArgumentException) {
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM dish'));
        }
    }

    public static function invalidRecipeQuantities(): iterable
    {
        yield ['0'];
        yield ['-1'];
        yield ['0.0001'];
        yield ['1e3'];
        yield [0.5];
    }

    public function testActiveDishRequiresRecipeInstructionsAndDirectIngredients(): void
    {
        $actor = $this->staff();
        $dish = $this->recipes()->createDish($actor, 'Draft', 'STARTER', '10');
        self::assertFalse($dish->isAvailable());
        self::assertFalse($dish->isActive);
        try {
            $this->recipes()->setDishActive($actor, $dish->getId(), true);
            self::fail('Incomplete dish cannot be activated.');
        } catch (BusinessRuleViolation) {
            self::assertFalse($this->db()->fetchOne('SELECT is_active FROM dish WHERE id = ?', [$dish->getId()]));
        }
        $raw = $this->raw(stock: '100', cost: '0.12345678');
        $this->recipes()->setDishRecipe($actor, $dish->getId(), 'Assemble.', [$raw->getId() => '0.5']);
        $active = $this->recipes()->setDishActive($actor, $dish->getId(), true);
        self::assertTrue($active->isActive);
        self::assertTrue($active->isAvailable());
        self::assertSame('0.06172839', $active->cost);
    }

    public function testActiveDishCannotLoseItsEntireRecipeAndFailureRollsBack(): void
    {
        $actor = $this->staff();
        $raw = $this->raw(stock: '100');
        $dish = $this->dish($actor, $raw, 'STARTER');
        try {
            $this->recipes()->setDishRecipe($actor, $dish->getId(), '', []);
            self::fail('An active dish needs its recipe.');
        } catch (BusinessRuleViolation) {
            self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM dish_ingredient WHERE dish_id = ?', [$dish->getId()]));
            self::assertTrue($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dish->getId()]));
        }
    }

    public function testRecipeChangesAndDeletionRefreshAvailabilityWithoutReactivation(): void
    {
        $actor = $this->staff();
        $raw = $this->raw(stock: '10', cost: '0.2');
        $dish = $this->dish($actor, $raw, 'STARTER');
        $lineId = $this->db()->fetchOne('SELECT id FROM dish_ingredient WHERE dish_id = ?', [$dish->getId()]);
        $short = $this->recipes()->setDishRecipe($actor, $dish->getId(), 'Assemble.', [$raw->getId() => '11']);
        self::assertFalse($short->isAvailable());
        self::assertSame('2.20000000', $short->cost);
        self::assertSame($lineId, $this->db()->fetchOne('SELECT id FROM dish_ingredient WHERE dish_id = ?', [$dish->getId()]));
        $this->recipes()->setDishActive($actor, $dish->getId(), false);
        $restored = $this->recipes()->setDishRecipe($actor, $dish->getId(), 'Assemble.', [$raw->getId() => '1']);
        self::assertTrue($restored->isAvailable());
        self::assertFalse($restored->isActive);
        $empty = $this->recipes()->setDishRecipe($actor, $dish->getId(), '', []);
        self::assertFalse($empty->isAvailable());
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM dish_ingredient WHERE dish_id = ?', [$dish->getId()]));
    }

    public function testMovingARecipeLineRefreshesBothOldAndNewDishTriggers(): void
    {
        $actor = $this->staff();
        $raw = $this->raw(stock: '10');
        $old = $this->dish($actor, $raw, 'STARTER');
        $this->recipes()->setDishActive($actor, $old->getId(), false);
        $new = $this->recipes()->createDish($actor, 'New', 'STARTER', '10');
        $lineId = (int) $this->db()->fetchOne('SELECT id FROM dish_ingredient WHERE dish_id = ?', [$old->getId()]);
        self::getContainer()->get(BusinessTransaction::class)->run($actor, Capability::ManageCatalog, function () use ($lineId, $new): void {
            $locks = self::getContainer()->get(EntityLock::class);
            $line = $locks->get(DishIngredient::class, $lineId);
            $line->moveToDish($locks->get(Dish::class, $new->getId()));
        });
        self::assertFalse($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$old->getId()]));
        self::assertTrue($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$new->getId()]));
        self::assertFalse($this->db()->fetchOne('SELECT is_active FROM dish WHERE id = ?', [$old->getId()]));
    }

    public function testDeactivationKeepsExistingStockAndRecipeButForbidsNewReferences(): void
    {
        $actor = $this->staff();
        $raw = $this->raw(stock: '10');
        $dish = $this->dish($actor, $raw, 'STARTER');
        $this->recipes()->updateIngredient($actor, $raw->getId(), 'Existing usable stock', '0', false);
        self::assertTrue($this->db()->fetchOne('SELECT is_available FROM dish WHERE id = ?', [$dish->getId()]));
        $this->recipes()->setDishRecipe($actor, $dish->getId(), 'Use existing stock.', [$raw->getId() => '2']);
        self::assertSame('10.000', $this->db()->fetchOne('SELECT stock_quantity FROM ingredient WHERE id = ?', [$raw->getId()]));
        $this->expectException(BusinessRuleViolation::class);
        $this->recipes()->createDish($actor, 'New reference', 'STARTER', '10', ingredients: [$raw->getId() => '1']);
    }

    public function testPreparedRecipeAllowsRetainedInactiveComponentButNotANewOne(): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        $second = $this->raw('Second');
        $prepared = $this->recipes()->createIngredient($actor, 'Prepared', IngredientType::Prepared, Unit::Gram, 'Cook.', '1', [$raw->getId() => '1']);
        $this->recipes()->updateIngredient($actor, $raw->getId(), 'Raw', '0', false);
        $this->recipes()->setPreparedRecipe($actor, $prepared->getId(), 'Updated.', '2', [$raw->getId() => '2']);
        $this->recipes()->updateIngredient($actor, $second->getId(), 'Second', '0', false);
        $this->expectException(BusinessRuleViolation::class);
        $this->recipes()->setPreparedRecipe($actor, $prepared->getId(), 'Invalid.', '2', [$raw->getId() => '2', $second->getId() => '1']);
    }

    public function testMenuCreationUpdatesOptionsInPlaceAndValidatesActivation(): void
    {
        $actor = $this->staff();
        $raw = $this->raw(stock: '100');
        $ids = [];
        foreach (MenuService::CATEGORIES as $category) {
            $ids[] = $this->dish($actor, $raw, $category)->getId();
        }
        $menu = $this->menus()->create($actor, 'Menu', '150', $ids, true);
        $lineIds = $this->db()->fetchFirstColumn('SELECT id FROM menu_dish ORDER BY id');
        $this->menus()->update($actor, $menu->getId(), 'Renamed', '155', $ids, true);
        self::assertSame($lineIds, $this->db()->fetchFirstColumn('SELECT id FROM menu_dish ORDER BY id'));
        self::assertSame('155.00', $this->db()->fetchOne('SELECT selling_price FROM menu WHERE id = ?', [$menu->getId()]));
        $draft = $this->menus()->create($actor, 'Incomplete', '100', [$ids[0]], false);
        try {
            $this->menus()->setActive($actor, $draft->getId(), true);
            self::fail('An active menu must have all categories.');
        } catch (BusinessRuleViolation) {
            self::assertFalse($this->db()->fetchOne('SELECT is_active FROM menu WHERE id = ?', [$draft->getId()]));
        }
        $this->menus()->setActive($actor, $menu->getId(), false);
        $this->menus()->update($actor, $menu->getId(), 'Reduced', '100', [$ids[0]], false);
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM menu_dish WHERE menu_id = ?', [$menu->getId()]));
    }

    public function testDuplicateMenuOptionsCannotCreatePartialMenu(): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        $dish = $this->dish($actor, $raw, 'STARTER');
        try {
            $this->menus()->create($actor, 'Invalid', '10', [$dish->getId(), $dish->getId()]);
            self::fail('Duplicate menu options are invalid.');
        } catch (BusinessRuleViolation) {
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM menu'));
        }
    }

    public function testCatalogEditsPreserveHistoricalMenuNamePriceAndIngredientRequirements(): void
    {
        $actor = $this->staff();
        $raw = $this->raw(stock: '100');
        $dish = $this->dish($actor, $raw, 'STARTER');
        $menu = $this->menus()->create($actor, 'Original menu', '150', [$dish->getId()]);
        $table = new RestaurantTable(1, 4);
        $order = new CustomerOrder('HISTORICAL', $table, $this->em()->getReference(User::class, $actor->getId()), OrderStatus::Draft);
        $group = new OrderedMenu($order, $this->em()->getReference(Menu::class, $menu->getId()), 'Original menu', '150.00');
        $item = new OrderItem($order, $this->em()->getReference(Dish::class, $dish->getId()), 'Dish STARTER', 1, '65.00', '2.50000000', OrderItemStatus::Pending, $group);
        $requirement = new OrderIngredient($item, $this->em()->getReference(Ingredient::class, $raw->getId()), '1.000', '0.20000000');
        $this->save($table, $order, $group, $item, $requirement);
        $before = $this->db()->fetchAssociative('SELECT dish_name_snapshot, unit_price, unit_cost FROM order_item WHERE id = ?', [$item->getId()]);
        $this->menus()->update($actor, $menu->getId(), 'New menu', '200', [], false);
        $this->recipes()->setDishRecipe($actor, $dish->getId(), 'New recipe.', [$raw->getId() => '10']);
        $this->recipes()->updateDish($actor, $dish->getId(), 'New dish', 'STARTER', 'New description');
        self::assertSame($before, $this->db()->fetchAssociative('SELECT dish_name_snapshot, unit_price, unit_cost FROM order_item WHERE id = ?', [$item->getId()]));
        self::assertSame(['menu_name_snapshot' => 'Original menu', 'selling_price' => '150.00'], $this->db()->fetchAssociative('SELECT menu_name_snapshot, selling_price FROM ordered_menu WHERE id = ?', [$group->getId()]));
        self::assertSame(['quantity' => '1.000', 'unit_cost_snapshot' => '0.20000000'], $this->db()->fetchAssociative('SELECT quantity, unit_cost_snapshot FROM order_ingredient WHERE id = ?', [$requirement->getId()]));
    }

    public function testDishCategoryCannotInvalidateAnExistingMenu(): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        $dish = $this->dish($actor, $raw, 'STARTER');
        $this->menus()->create($actor, 'Draft menu', '10', [$dish->getId()]);
        $this->expectException(BusinessRuleViolation::class);
        $this->recipes()->updateDish($actor, $dish->getId(), 'Dish', 'DESSERT');
    }

    public function testPricingRulesAreValidatedUpsertsAndDoNotRepriceDishes(): void
    {
        $actor = $this->staff();
        $rule = $this->recipes()->setPricingRule($actor, 'STARTER', '65');
        $raw = $this->raw();
        $dish = $this->recipes()->createDish($actor, 'Auto approved', 'STARTER', '12.34', PricingMode::Automatic, 'Cook.', [$raw->getId() => '1'], true);
        $updated = $this->recipes()->setPricingRule($actor, 'STARTER', '60.12345');
        self::assertSame($rule->getId(), $updated->getId());
        self::assertSame('60.1235', $updated->targetMargin);
        self::assertSame('12.34', $this->db()->fetchOne('SELECT selling_price FROM dish WHERE id = ?', [$dish->getId()]));
        $this->expectException(BusinessRuleViolation::class);
        $this->recipes()->setPricingRule($actor, 'STARTER', '99.99999');
    }

    public function testChefCanReadProductionRecipeWithoutReceivingFinancialFields(): void
    {
        $actor = $this->staff();
        $chef = $this->staff(UserRole::Chef);
        $raw = $this->raw();
        $prepared = $this->recipes()->createIngredient($actor, 'Prepared', IngredientType::Prepared, Unit::Gram, 'Cook.', '10', [$raw->getId() => '5']);
        $recipe = $this->recipes()->productionRecipe($chef, $prepared->getId());
        self::assertSame('Cook.', $recipe['instructions']);
        self::assertSame('5.000', $recipe['components'][0]['quantity']);
        self::assertArrayNotHasKey('unitCost', $recipe);
        self::assertArrayNotHasKey('unitCost', $recipe['components'][0]);
        $this->expectException(AccessDeniedException::class);
        $this->recipes()->updateIngredient($chef, $raw->getId(), 'Unauthorized', '0', false);
    }

    public function testWaiterCannotReadProductionRecipeOrMutateMenus(): void
    {
        $waiter = $this->staff(UserRole::Waiter);
        foreach (['read', 'write'] as $operation) {
            try {
                $operation === 'read' ? $this->recipes()->productionRecipe($waiter, 1) : $this->menus()->create($waiter, 'Unauthorized', '1');
                self::fail('Waiter must not access catalog management or production recipes.');
            } catch (AccessDeniedException) {
                self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM menu'));
            }
        }
    }

    public function testPersistedActorIsAuthoritativeForCatalogAuthorization(): void
    {
        $actor = $this->staff();
        $this->db()->executeStatement('UPDATE app_user SET is_active = false WHERE id = ?', [$actor->getId()]);
        $this->expectException(AccessDeniedException::class);
        $this->recipes()->createIngredient($actor, 'Forbidden', IngredientType::Raw, Unit::Gram);
    }

    #[DataProvider('associationTables')]
    public function testDatabaseRejectsDuplicateAssociationPairs(string $table): void
    {
        $actor = $this->staff();
        $raw = $this->raw();
        $dish = $this->dish($actor, $raw, 'STARTER');
        $prepared = $this->recipes()->createIngredient($actor, 'Prepared', IngredientType::Prepared, Unit::Gram, 'Cook.', '1', [$raw->getId() => '1']);
        $menu = $this->menus()->create($actor, 'Menu', '1', [$dish->getId()]);
        $columns = match ($table) {
            'dish_ingredient' => ['dish_id' => $dish->getId(), 'ingredient_id' => $raw->getId(), 'quantity' => '1'],
            'ingredient_component' => ['parent_ingredient_id' => $prepared->getId(), 'component_ingredient_id' => $raw->getId(), 'quantity' => '1'],
            'menu_dish' => ['menu_id' => $menu->getId(), 'dish_id' => $dish->getId()],
        };
        $this->expectException(UniqueConstraintViolationException::class);
        $this->db()->insert($table, $columns);
    }

    public static function associationTables(): iterable
    {
        yield ['dish_ingredient'];
        yield ['ingredient_component'];
        yield ['menu_dish'];
    }

    private function recipes(): RecipeService
    {
        return self::getContainer()->get(RecipeService::class);
    }

    private function menus(): MenuService
    {
        return self::getContainer()->get(MenuService::class);
    }

    private function raw(string $name = 'Raw', string $stock = '0', string $cost = '0.2'): Ingredient
    {
        $ingredient = new Ingredient($name, IngredientType::Raw, Unit::Gram, stockQuantity: $stock, unitCost: $cost);
        $this->save($ingredient);

        return $ingredient;
    }

    private function dish(User $actor, Ingredient $ingredient, string $category): Dish
    {
        return $this->recipes()->createDish($actor, 'Dish ' . $category, $category, '65', recipe: 'Cook.', ingredients: [$ingredient->getId() => '1'], active: true);
    }
}
