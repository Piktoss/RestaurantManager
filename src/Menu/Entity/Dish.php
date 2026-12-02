<?php

declare(strict_types=1);

namespace App\Menu\Entity;

use App\Menu\Enum\PricingMode;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'dish')]
#[ORM\Index(columns: ['category'])]
class Dish
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, DishIngredient> */
    #[ORM\OneToMany(targetEntity: DishIngredient::class, mappedBy: 'dish')]
    private Collection $ingredients;

    #[ORM\Column(insertable: false, updatable: false, generated: 'ALWAYS', options: ['default' => false])]
    private bool $isAvailable = false;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\Column]
        public string $category,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 2)]
        public string $sellingPrice,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8)]
        public string $cost,
        #[ORM\Column(enumType: PricingMode::class)]
        public PricingMode $pricingMode,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $description = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $recipe = null,
        #[ORM\Column(nullable: true)]
        public ?string $image = null,
        #[ORM\Column]
        public bool $isActive = true,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $updatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
    ) {
        $this->ingredients = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return Collection<int, DishIngredient> */
    public function getIngredients(): Collection
    {
        return $this->ingredients;
    }

    public function isAvailable(): bool
    {
        return $this->isAvailable;
    }
}
