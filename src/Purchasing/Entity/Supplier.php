<?php

declare(strict_types=1);

namespace App\Purchasing\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'supplier')]
class Supplier
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\Column(nullable: true)]
        public ?string $email = null,
        #[ORM\Column(nullable: true)]
        public ?string $phone = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $address = null,
        #[ORM\Column]
        public bool $isActive = true,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
