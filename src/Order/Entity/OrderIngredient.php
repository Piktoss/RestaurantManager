<?php

declare(strict_types=1);

namespace App\Order\Entity;

use App\Menu\Entity\Ingredient;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'order_ingredient')]
#[ORM\UniqueConstraint(columns: ['order_item_id', 'ingredient_id'])]
class OrderIngredient
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'ingredients')]
        #[ORM\JoinColumn(name: 'order_item_id', nullable: false)]
        public readonly OrderItem $orderItem,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'ingredient_id', nullable: false)]
        public Ingredient $ingredient,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $quantity,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8)]
        public string $unitCostSnapshot,
    ) {
        $orderItem->getIngredients()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
