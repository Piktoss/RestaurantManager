<?php

declare(strict_types=1);

namespace App\Purchasing\Entity;

use App\Purchasing\Enum\PurchaseStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'purchase')]
#[ORM\Index(columns: ['status'])]
#[ORM\Index(columns: ['created_at'])]
#[ORM\Index(columns: ['received_at'])]
class Purchase
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, PurchaseItem> */
    #[ORM\OneToMany(targetEntity: PurchaseItem::class, mappedBy: 'purchase')]
    private Collection $items;

    public function __construct(
        #[ORM\Column(unique: true)]
        public string $reference,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'supplier_id', nullable: false)]
        public Supplier $supplier,
        #[ORM\Column(enumType: PurchaseStatus::class)]
        public PurchaseStatus $status,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $receivedAt = null,
    ) {
        $this->items = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return Collection<int, PurchaseItem> */
    public function getItems(): Collection
    {
        return $this->items;
    }
}
