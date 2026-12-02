<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Entity\Menu;
use App\Menu\Entity\MenuDish;
use App\Menu\Repository\MenuRepository;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MenuService
{
    public const CATEGORIES = ['STARTER', 'MAIN_COURSE', 'DESSERT'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private MenuRepository $menus,
    ) {
    }

    /** @param list<int> $dishIds */
    public function create(User $actor, string $name, string $sellingPrice, array $dishIds = [], bool $active = false, ?string $description = null): Menu
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($name, $sellingPrice, $dishIds, $active, $description): Menu {
            $options = $this->options($dishIds, $active);
            $menu = new Menu($this->name($name), Decimal::money($sellingPrice), $description, $active);
            $this->entityManager->persist($menu);
            foreach ($options as $dish) {
                $this->entityManager->persist(new MenuDish($menu, $dish));
            }

            return $menu;
        });
    }

    /** @param list<int> $dishIds */
    public function update(User $actor, int $id, string $name, string $sellingPrice, array $dishIds, bool $active, ?string $description = null): Menu
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($id, $name, $sellingPrice, $dishIds, $active, $description): Menu {
            $menu = $this->locks->get(Menu::class, $id);
            $options = $this->options($dishIds, $active);
            $menu->name = $this->name($name);
            $menu->sellingPrice = Decimal::money($sellingPrice);
            $menu->description = $description;
            $menu->isActive = $active;
            foreach ($this->menus->menuLines($id) as $line) {
                $dishId = $line->dish->getId();
                if (isset($options[$dishId])) {
                    unset($options[$dishId]);
                } else {
                    $menu->getDishes()->removeElement($line);
                    $this->entityManager->remove($line);
                }
            }
            foreach ($options as $dish) {
                $this->entityManager->persist(new MenuDish($menu, $dish));
            }

            return $menu;
        });
    }

    public function setActive(User $actor, int $id, bool $active): Menu
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($id, $active): Menu {
            $menu = $this->locks->get(Menu::class, $id);
            self::validateOptions(array_values($this->menus->menuOptionCategories($id)), $active);
            $menu->isActive = $active;

            return $menu;
        });
    }

    public static function assertCategory(string $category): void
    {
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new BusinessRuleViolation('Unsupported dish category.');
        }
    }

    /** @param list<string> $categories */
    public static function validateOptions(array $categories, bool $active): void
    {
        foreach ($categories as $category) {
            self::assertCategory($category);
        }
        if ($active && array_diff(self::CATEGORIES, $categories) !== []) {
            throw new BusinessRuleViolation('An active menu needs a starter, a main course and a dessert option.');
        }
    }

    /**
     * Membership/category policy; OrderService separately validates active state and combined stock.
     * @param array<int, string> $optionCategories
     * @param list<int> $selectedDishIds
     * @return array<string, int>
     */
    public static function validateSelection(array $optionCategories, array $selectedDishIds): array
    {
        if (count($selectedDishIds) !== 3 || count(array_unique($selectedDishIds, SORT_REGULAR)) !== 3) {
            throw new BusinessRuleViolation('Select three distinct dishes for a menu.');
        }
        $selection = [];
        foreach ($selectedDishIds as $id) {
            if (!is_int($id) || $id <= 0 || !isset($optionCategories[$id])) {
                throw new BusinessRuleViolation('A selected dish is not an option in this menu.');
            }
            $category = $optionCategories[$id];
            self::assertCategory($category);
            if (isset($selection[$category])) {
                throw new BusinessRuleViolation('Select exactly one dish per menu category.');
            }
            $selection[$category] = $id;
        }
        self::validateOptions(array_keys($selection), true);
        $ordered = [];
        foreach (self::CATEGORIES as $category) {
            $ordered[$category] = $selection[$category];
        }

        return $ordered;
    }

    /** @return array<int, Dish> */
    private function options(array $ids, bool $active): array
    {
        if (count(array_unique($ids, SORT_REGULAR)) !== count($ids)) {
            throw new BusinessRuleViolation('Menu options cannot contain duplicate dishes.');
        }
        sort($ids, SORT_NUMERIC);
        $dishes = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new BusinessRuleViolation('A persisted dish identifier is required.');
            }
            $dishes[$id] = $this->locks->get(Dish::class, $id);
        }
        self::validateOptions(array_map(static fn (Dish $dish): string => $dish->category, array_values($dishes)), $active);

        return $dishes;
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new BusinessRuleViolation('A menu name of at most 255 characters is required.');
        }

        return $name;
    }
}
