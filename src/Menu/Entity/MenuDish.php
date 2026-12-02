<?php

declare(strict_types=1);

namespace App\Menu\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'menu_dish')]
#[ORM\UniqueConstraint(columns: ['menu_id', 'dish_id'])]
class MenuDish
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'dishes')]
        #[ORM\JoinColumn(name: 'menu_id', nullable: false)]
        public readonly Menu $menu,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'dish_id', nullable: false)]
        public Dish $dish,
    ) {
        $menu->getDishes()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
