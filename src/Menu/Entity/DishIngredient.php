<?php

declare(strict_types=1);

namespace App\Menu\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'dish_ingredient')]
#[ORM\UniqueConstraint(columns: ['dish_id', 'ingredient_id'])]
class DishIngredient
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'ingredients')]
        #[ORM\JoinColumn(name: 'dish_id', nullable: false)]
        private Dish $dish,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'ingredient_id', nullable: false)]
        public Ingredient $ingredient,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $quantity,
    ) {
        $dish->getIngredients()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDish(): Dish
    {
        return $this->dish;
    }

    public function moveToDish(Dish $dish): void
    {
        if ($this->dish !== $dish) {
            $this->dish->getIngredients()->removeElement($this);
            $this->dish = $dish;
            $dish->getIngredients()->add($this);
        }
    }
}
