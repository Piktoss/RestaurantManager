<?php

declare(strict_types=1);

namespace App\Menu\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'pricing_rule')]
class PricingRule
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(unique: true)]
        public string $category,
        #[ORM\Column(type: Types::DECIMAL, precision: 7, scale: 4)]
        public string $targetMargin,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
