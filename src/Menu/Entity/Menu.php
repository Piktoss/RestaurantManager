<?php

declare(strict_types=1);

namespace App\Menu\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'menu')]
class Menu
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, MenuDish> */
    #[ORM\OneToMany(targetEntity: MenuDish::class, mappedBy: 'menu')]
    private Collection $dishes;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 2)]
        public string $sellingPrice,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $description = null,
        #[ORM\Column]
        public bool $isActive = true,
    ) {
        $this->dishes = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return Collection<int, MenuDish> */
    public function getDishes(): Collection
    {
        return $this->dishes;
    }
}
