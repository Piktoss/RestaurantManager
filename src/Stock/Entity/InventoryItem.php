<?php

declare(strict_types=1);

namespace App\Stock\Entity;

use App\Menu\Entity\Ingredient;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inventory_item')]
#[ORM\UniqueConstraint(columns: ['inventory_id', 'ingredient_id'])]
class InventoryItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'items')]
        #[ORM\JoinColumn(name: 'inventory_id', nullable: false)]
        public readonly Inventory $inventory,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'ingredient_id', nullable: false)]
        public Ingredient $ingredient,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $expectedQuantity,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3, nullable: true)]
        public ?string $countedQuantity = null,
    ) {
        $inventory->getItems()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
