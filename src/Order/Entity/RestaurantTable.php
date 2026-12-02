<?php

declare(strict_types=1);

namespace App\Order\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'restaurant_table')]
class RestaurantTable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(unique: true)]
        public int $number,
        #[ORM\Column]
        public int $capacity,
        #[ORM\Column]
        public bool $isActive = true,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
