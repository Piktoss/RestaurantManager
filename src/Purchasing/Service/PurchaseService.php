<?php

declare(strict_types=1);

namespace App\Purchasing\Service;

use App\Auth\Entity\User;
use App\Menu\Enum\IngredientType;
use App\Menu\Service\FoodCostService;
use App\Purchasing\Entity\Purchase;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\PurchaseItem;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Enum\PurchaseStatus;
use App\Purchasing\Exception\AlreadyReceived;
use App\Purchasing\Repository\PurchaseRepository;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Enum\StockMovementType;
use App\Stock\Service\StockService;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class PurchaseService
{
    public function __construct(
        private EntityManagerInterface $em,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private PurchaseRepository $purchases,
        private StockService $stock,
        private ClockInterface $clock,
        private FoodCostService $foodCosts,
    ) {
    }

    /** @param list<array{productId: int, quantity: string, unitPrice: string}> $lines */
    public function create(User $actor, int $supplierId, array $lines): Purchase
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($supplierId, $lines): Purchase {
            $supplier = $this->locks->get(Supplier::class, $supplierId);
            if (!$supplier->isActive) {
                throw new BusinessRuleViolation('An active supplier is required.');
            }
            $purchase = new Purchase('PUR-'.bin2hex(random_bytes(12)), $supplier, PurchaseStatus::Draft, $this->clock->now()->setTimezone(new DateTimeZone('UTC')));
            $this->em->persist($purchase);
            $this->setLines($purchase, $lines);

            return $purchase;
        });
    }

    public function replaceLines(User $actor, int $purchaseId, array $lines): Purchase
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($purchaseId, $lines): Purchase {
            $purchase = $this->locks->get(Purchase::class, $purchaseId);
            $this->assertStatus($purchase, PurchaseStatus::Draft);
            $existing = [];
            foreach ($this->purchases->lines($purchaseId) as $line) {
                $existing[$line->product->getId()] = $line;
            }
            $this->setLines($purchase, $lines, $existing);

            return $purchase;
        });
    }

    public function order(User $actor, int $purchaseId): Purchase
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($purchaseId): Purchase {
            $purchase = $this->locks->get(Purchase::class, $purchaseId);
            $this->assertStatus($purchase, PurchaseStatus::Draft);
            $supplier = $this->locks->get(Supplier::class, $purchase->supplier->getId());
            if (!$supplier->isActive) {
                throw new BusinessRuleViolation('An active supplier is required.');
            }
            $lines = $this->purchases->lines($purchaseId);
            if ($lines === []) {
                throw new BusinessRuleViolation('A purchase needs at least one line.');
            }
            foreach ($lines as $line) {
                $product = $this->locks->get(PurchasedProduct::class, $line->product->getId());
                $this->assertProduct($product);
                $line->packageQuantitySnapshot = Decimal::quantity($product->packageQuantity);
                PurchaseMath::baseQuantity($line->quantity, $line->packageQuantitySnapshot);
                PurchaseMath::lineValue($line->quantity, $line->unitPrice);
            }
            $purchase->status = PurchaseStatus::Ordered;

            return $purchase;
        });
    }

    public function receive(User $actor, int $purchaseId): Purchase
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($purchaseId): Purchase {
            $purchase = $this->locks->get(Purchase::class, $purchaseId);
            $this->assertStatus($purchase, PurchaseStatus::Ordered);
            $lines = $this->purchases->lines($purchaseId);
            if ($lines === []) {
                throw new BusinessRuleViolation('A purchase needs at least one line.');
            }
            $ids = array_map(static fn (PurchaseItem $line): int => $line->product->ingredient->getId(), $lines);
            $ingredients = $this->locks->ingredients($ids);
            foreach ($lines as $line) {
                $ingredient = $ingredients[$line->product->ingredient->getId()];
                if ($ingredient->type !== IngredientType::Raw || !$ingredient->isActive) {
                    throw new BusinessRuleViolation('A receipt requires active raw ingredients.');
                }
                $this->stock->increase($ingredient, PurchaseMath::baseQuantity($line->quantity, $line->packageQuantitySnapshot),
                    PurchaseMath::lineValue($line->quantity, $line->unitPrice), StockMovementType::Purchase, $line, 'Purchase receipt '.$purchase->reference);
            }
            $this->foodCosts->refreshForIngredients(array_keys($ingredients));
            $purchase->status = PurchaseStatus::Received;
            $purchase->receivedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return $purchase;
        });
    }

    public function cancel(User $actor, int $purchaseId): Purchase
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($purchaseId): Purchase {
            $purchase = $this->locks->get(Purchase::class, $purchaseId);
            if ($purchase->status === PurchaseStatus::Received) {
                throw new AlreadyReceived();
            }
            if (!in_array($purchase->status, [PurchaseStatus::Draft, PurchaseStatus::Ordered], true)) {
                throw new BusinessRuleViolation('This purchase is already terminal.');
            }
            $purchase->status = PurchaseStatus::Cancelled;

            return $purchase;
        });
    }

    public function total(User $actor, int $purchaseId): string
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($purchaseId): string {
            $this->locks->get(Purchase::class, $purchaseId);
            $total = '0';
            foreach ($this->purchases->lines($purchaseId) as $line) {
                $total = Decimal::add($total, PurchaseMath::lineValue($line->quantity, $line->unitPrice));
            }

            return Decimal::money($total);
        });
    }

    private function setLines(Purchase $purchase, array $lines, array $existing = []): void
    {
        if ($lines === []) {
            throw new BusinessRuleViolation('A purchase needs at least one line.');
        }
        $seen = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !is_int($line['productId'] ?? null)
                || !is_string($line['quantity'] ?? null) || !is_string($line['unitPrice'] ?? null)
                || isset($seen[$line['productId']])) {
                throw new BusinessRuleViolation('Distinct products and decimal-string quantities/prices are required.');
            }
            $product = $this->locks->get(PurchasedProduct::class, $line['productId']);
            $this->assertProduct($product);
            $quantity = Decimal::quantity($line['quantity']);
            $price = Decimal::money($line['unitPrice']);
            PurchaseMath::baseQuantity($quantity, $product->packageQuantity);
            $item = $existing[$line['productId']] ?? new PurchaseItem($purchase, $product, $quantity, Decimal::quantity($product->packageQuantity), $price);
            $item->quantity = $quantity;
            $item->packageQuantitySnapshot = Decimal::quantity($product->packageQuantity);
            $item->unitPrice = $price;
            $this->em->persist($item);
            $seen[$line['productId']] = true;
        }
        foreach ($existing as $productId => $item) {
            if (!isset($seen[$productId])) {
                $purchase->getItems()->removeElement($item);
                $this->em->remove($item);
            }
        }
    }

    private function assertProduct(PurchasedProduct $product): void
    {
        $ingredient = $this->locks->ingredients([$product->ingredient->getId()])[$product->ingredient->getId()];
        if (!$ingredient->isActive || $ingredient->type !== IngredientType::Raw) {
            throw new BusinessRuleViolation('Purchases require active raw ingredients.');
        }
    }

    private function assertStatus(Purchase $purchase, PurchaseStatus $expected): void
    {
        if ($purchase->status === PurchaseStatus::Received) {
            throw new AlreadyReceived();
        }
        if ($purchase->status !== $expected) {
            throw new BusinessRuleViolation('Invalid purchase status transition.');
        }
    }
}
