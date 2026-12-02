<?php

declare(strict_types=1);

namespace App\Menu\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ingredient_component')]
#[ORM\UniqueConstraint(columns: ['parent_ingredient_id', 'component_ingredient_id'])]
class IngredientComponent
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'components')]
        #[ORM\JoinColumn(name: 'parent_ingredient_id', nullable: false)]
        public readonly Ingredient $parentIngredient,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'component_ingredient_id', nullable: false)]
        public Ingredient $componentIngredient,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $quantity,
    ) {
        $parentIngredient->getComponents()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
