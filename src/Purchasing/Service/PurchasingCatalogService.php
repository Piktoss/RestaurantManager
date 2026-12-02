<?php

declare(strict_types=1);

namespace App\Purchasing\Service;

use App\Auth\Entity\User;
use App\Menu\Entity\Ingredient;
use App\Menu\Enum\IngredientType;
use App\Purchasing\Entity\PurchasedProduct;
use App\Purchasing\Entity\Supplier;
use App\Purchasing\Repository\PurchaseRepository;
use App\Shared\Enum\Capability;
use App\Shared\Enum\Unit;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\EntityLock;
use App\Shared\Service\UnitConverter;
use Doctrine\ORM\EntityManagerInterface;

final readonly class PurchasingCatalogService
{
    public function __construct(
        private EntityManagerInterface $em,
        private BusinessTransaction $transactions,
        private EntityLock $locks,
        private PurchaseRepository $purchases,
        private UnitConverter $units,
    ) {
    }

    public function saveSupplier(User $actor, ?int $id, string $name, ?string $email = null, ?string $phone = null, ?string $address = null, bool $active = true): Supplier
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($id, $name, $email, $phone, $address, $active): Supplier {
            $name = $this->text($name);
            $email = $email === null || trim($email) === '' ? null : trim($email);
            if ($email !== null && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255)) {
                throw new BusinessRuleViolation('A valid supplier email is required.');
            }
            $phone = $phone === null ? null : $this->text($phone);
            $supplier = $id === null ? new Supplier($name) : $this->locks->get(Supplier::class, $id);
            $supplier->name = $name;
            $supplier->email = $email;
            $supplier->phone = $phone;
            $supplier->address = $address;
            $supplier->isActive = $active;
            $this->em->persist($supplier);

            return $supplier;
        });
    }

    public function saveProduct(User $actor, ?int $id, int $ingredientId, string $name, string $packageQuantity, Unit|string $inputUnit, ?string $brand = null, ?string $barcode = null): PurchasedProduct
    {
        return $this->transactions->run($actor, Capability::Purchasing, function () use ($id, $ingredientId, $name, $packageQuantity, $inputUnit, $brand, $barcode): PurchasedProduct {
            $ingredient = $this->locks->get(Ingredient::class, $ingredientId);
            if ($ingredient->type !== IngredientType::Raw || !$ingredient->isActive) {
                throw new BusinessRuleViolation('Purchased products require an active raw ingredient.');
            }
            $quantity = $this->units->toCanonical($packageQuantity, $inputUnit, $ingredient->unit);
            $name = $this->text($name);
            $product = $id === null ? new PurchasedProduct($ingredient, $name, $quantity) : $this->locks->get(PurchasedProduct::class, $id);
            if ($id !== null && $product->ingredient->getId() !== $ingredientId && $this->purchases->productWasUsed($id)) {
                throw new BusinessRuleViolation('Create a new product instead of remapping a historically used product.');
            }
            $product->ingredient = $ingredient;
            $product->name = $name;
            $product->packageQuantity = $quantity;
            $product->brand = $brand === null ? null : $this->text($brand);
            $product->barcode = $barcode === null ? null : $this->text($barcode);
            // Optional enrichment and explicit UNKNOWN status survive local edits.
            $this->em->persist($product);

            return $product;
        });
    }

    private function text(string $value): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new BusinessRuleViolation('A value of 1–255 printable characters is required.');
        }

        return $value;
    }
}
