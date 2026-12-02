<?php

declare(strict_types=1);

namespace App\Menu\Entity;

use App\Menu\Enum\IngredientType;
use App\Shared\Enum\Unit;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ingredient')]
class Ingredient
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, IngredientComponent> */
    #[ORM\OneToMany(targetEntity: IngredientComponent::class, mappedBy: 'parentIngredient')]
    private Collection $components;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\Column(enumType: IngredientType::class)]
        public IngredientType $type,
        #[ORM\Column(enumType: Unit::class)]
        public Unit $unit,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $stockQuantity = '0',
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $reservedQuantity = '0',
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $minimumStock = '0',
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8)]
        public string $unitCost = '0',
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $recipe = null,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3, nullable: true)]
        public ?string $yieldQuantity = null,
        #[ORM\Column]
        public bool $isActive = true,
    ) {
        $this->components = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return Collection<int, IngredientComponent> */
    public function getComponents(): Collection
    {
        return $this->components;
    }
}
