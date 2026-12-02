<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Auth\Entity\User;
use App\Menu\DTO\FoodCostEstimate;
use App\Menu\Entity\Dish;
use App\Menu\Entity\PricingRule;
use App\Menu\Enum\PricingMode;
use App\Menu\Repository\MenuRepository;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** AUTOMATIC means eligible for explicit manager approval, never background repricing. */
final readonly class PricingService
{
    public function __construct(
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private MenuRepository $menus,
        private FoodCostService $costs,
        private ClockInterface $clock,
    ) {
    }

    public function estimate(User $actor, int $dishId): FoodCostEstimate
    {
        return $this->transactions->run($actor, Capability::Financial, fn (): FoodCostEstimate => $this->costs->estimate($dishId));
    }

    public function suggest(User $actor, int $dishId): string
    {
        return $this->transactions->run($actor, Capability::Financial, function () use ($dishId): string {
            $dish = $this->locks->get(Dish::class, $dishId);
            $estimate = $this->costs->estimate($dishId);

            return PricingCalculator::suggest($this->knownCost($estimate), $this->rule($dish->category)->targetMargin);
        });
    }

    public function applyAutomatic(User $actor, int $dishId): Dish
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($dishId): Dish {
            $dish = $this->locks->get(Dish::class, $dishId);
            $this->apply($dish, $this->rule($dish->category));

            return $dish;
        });
    }

    /** @return array<int, string> Applied approved prices, automatic-mode dishes only. */
    public function applyCategory(User $actor, string $category): array
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($category): array {
            MenuService::assertCategory($category);
            $rule = $this->rule($category);
            $prices = [];
            foreach ($this->menus->automaticDishIds($category) as $id) {
                $dish = $this->locks->get(Dish::class, $id);
                $this->apply($dish, $rule);
                $prices[$id] = $dish->sellingPrice;
            }

            return $prices;
        });
    }

    public function setManualPrice(User $actor, int $dishId, string $price): Dish
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($dishId, $price): Dish {
            $dish = $this->locks->get(Dish::class, $dishId);
            $dish->sellingPrice = Decimal::money($price);
            $dish->pricingMode = PricingMode::Manual;
            $dish->updatedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return $dish;
        });
    }

    public function setMode(User $actor, int $dishId, PricingMode $mode): Dish
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, function () use ($dishId, $mode): Dish {
            $dish = $this->locks->get(Dish::class, $dishId);
            $dish->pricingMode = $mode;
            $dish->updatedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return $dish;
        });
    }

    /** @return array<int, FoodCostEstimate> */
    public function refreshAllCosts(User $actor): array
    {
        return $this->transactions->run($actor, Capability::ManageCatalog, fn (): array => $this->costs->refreshAll());
    }

    private function rule(string $category): PricingRule
    {
        return $this->menus->pricingRule($category) ?? throw new BusinessRuleViolation('A category pricing rule is required.');
    }

    private function knownCost(FoodCostEstimate $estimate): string
    {
        return $estimate->exactCost ?? throw new BusinessRuleViolation('A known current food valuation is required before formula pricing.');
    }

    private function apply(Dish $dish, PricingRule $rule): void
    {
        if ($dish->pricingMode !== PricingMode::Automatic) {
            throw new BusinessRuleViolation('Manual selling prices cannot be overwritten by automatic pricing.');
        }
        $estimate = $this->costs->refreshDish($dish->getId());
        $dish->sellingPrice = PricingCalculator::suggest($this->knownCost($estimate), $rule->targetMargin);
        $dish->updatedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }
}
