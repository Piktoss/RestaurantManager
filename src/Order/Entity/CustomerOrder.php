<?php

declare(strict_types=1);

namespace App\Order\Entity;

use App\Auth\Entity\User;
use App\Order\Enum\OrderStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'customer_order')]
#[ORM\Index(columns: ['status'])]
#[ORM\Index(columns: ['created_at'])]
#[ORM\Index(columns: ['closed_at'])]
class CustomerOrder
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, OrderItem> */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'order')]
    private Collection $items;

    /** @var Collection<int, OrderedMenu> */
    #[ORM\OneToMany(targetEntity: OrderedMenu::class, mappedBy: 'order')]
    private Collection $orderedMenus;

    public function __construct(
        #[ORM\Column(unique: true)]
        public string $reference,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'table_id', nullable: false)]
        public RestaurantTable $table,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'waiter_id', nullable: false)]
        public User $waiter,
        #[ORM\Column(enumType: OrderStatus::class)]
        public OrderStatus $status,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $closedAt = null,
    ) {
        $this->items = new ArrayCollection();
        $this->orderedMenus = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return Collection<int, OrderItem> */
    public function getItems(): Collection
    {
        return $this->items;
    }

    /** @return Collection<int, OrderedMenu> */
    public function getOrderedMenus(): Collection
    {
        return $this->orderedMenus;
    }
}
