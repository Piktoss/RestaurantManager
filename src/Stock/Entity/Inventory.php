<?php

declare(strict_types=1);

namespace App\Stock\Entity;

use App\Auth\Entity\User;
use App\Stock\Enum\InventoryStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'inventory')]
#[ORM\Index(columns: ['status'])]
#[ORM\Index(columns: ['created_at'])]
#[ORM\Index(columns: ['validated_at'])]
class Inventory
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, InventoryItem> */
    #[ORM\OneToMany(targetEntity: InventoryItem::class, mappedBy: 'inventory')]
    private Collection $items;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'created_by_id', nullable: false)]
        public User $createdBy,
        #[ORM\Column(unique: true)]
        public string $reference,
        #[ORM\Column(enumType: InventoryStatus::class)]
        public InventoryStatus $status,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $validatedAt = null,
    ) {
        $this->items = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return Collection<int, InventoryItem> */
    public function getItems(): Collection
    {
        return $this->items;
    }
}
