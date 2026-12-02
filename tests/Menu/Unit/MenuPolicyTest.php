<?php

declare(strict_types=1);

namespace App\Tests\Menu\Unit;

use App\Menu\Service\MenuService;
use App\Shared\Exception\BusinessRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MenuPolicyTest extends TestCase
{
    public function testSelectionUsesMembershipAndOneOfEachCategoryInDeterministicOrder(): void
    {
        self::assertSame(
            ['STARTER' => 10, 'MAIN_COURSE' => 20, 'DESSERT' => 30],
            MenuService::validateSelection([10 => 'STARTER', 11 => 'STARTER', 20 => 'MAIN_COURSE', 30 => 'DESSERT'], [30, 10, 20]),
        );
        MenuService::validateOptions([], false);
        MenuService::validateOptions(['STARTER', 'MAIN_COURSE', 'DESSERT', 'STARTER'], true);
        $this->addToAssertionCount(2);
    }

    #[DataProvider('invalidSelections')]
    public function testInvalidSelectionIsRejected(array $options, array $selected): void
    {
        $this->expectException(BusinessRuleViolation::class);
        MenuService::validateSelection($options, $selected);
    }

    public static function invalidSelections(): iterable
    {
        $options = [1 => 'STARTER', 2 => 'MAIN_COURSE', 3 => 'DESSERT', 4 => 'STARTER'];
        yield 'missing' => [$options, [1, 2]];
        yield 'too-many' => [$options, [1, 2, 3, 4]];
        yield 'duplicate' => [$options, [1, 1, 3]];
        yield 'non-member' => [$options, [1, 2, 9]];
        yield 'wrong-category' => [$options, [1, 4, 3]];
        yield 'string-identifier' => [$options, ['1', 2, 3]];
        yield 'invalid-category' => [[1 => 'DRINK', 2 => 'MAIN_COURSE', 3 => 'DESSERT'], [1, 2, 3]];
    }

    #[DataProvider('invalidOptions')]
    public function testActiveMenusRequireAllCategoriesAndUnknownCategoriesAreAlwaysRejected(array $categories, bool $active): void
    {
        $this->expectException(BusinessRuleViolation::class);
        MenuService::validateOptions($categories, $active);
    }

    public static function invalidOptions(): iterable
    {
        yield [[], true];
        yield [['STARTER', 'MAIN_COURSE'], true];
        yield [['STARTER', 'STARTER', 'DESSERT'], true];
        yield [['DRINK'], false];
    }
}
