<?php

declare(strict_types=1);

namespace App\Stock\Entity;

use App\Auth\Entity\User;
use App\Menu\Entity\Ingredient;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'production_batch')]
#[ORM\Index(columns: ['created_at'])]
class ProductionBatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'ingredient_id', nullable: false)]
        public Ingredient $ingredient,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'prepared_by_id', nullable: false)]
        public User $preparedBy,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $plannedQuantity,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $producedQuantity,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8)]
        public string $totalCost,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
