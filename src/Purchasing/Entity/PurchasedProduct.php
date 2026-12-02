<?php

declare(strict_types=1);

namespace App\Purchasing\Entity;

use App\Menu\Entity\Ingredient;
use App\Purchasing\Enum\AllergenStatus;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'purchased_product')]
#[ORM\Index(columns: ['barcode'])]
class PurchasedProduct
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'ingredient_id', nullable: false)]
        public Ingredient $ingredient,
        #[ORM\Column]
        public string $name,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $packageQuantity,
        #[ORM\Column(nullable: true)]
        public ?string $brand = null,
        #[ORM\Column(nullable: true)]
        public ?string $barcode = null,
        #[ORM\Column(type: Types::JSON, nullable: true)]
        public ?array $allergens = null,
        #[ORM\Column(type: Types::JSON, nullable: true)]
        public ?array $traces = null,
        #[ORM\Column(enumType: AllergenStatus::class)]
        public AllergenStatus $allergenStatus = AllergenStatus::Unknown,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $lastSyncedAt = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
