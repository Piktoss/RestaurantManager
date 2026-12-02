<?php

declare(strict_types=1);

namespace App\Order\Entity;

use App\Menu\Entity\Dish;
use App\Order\Enum\OrderItemStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'order_item')]
#[ORM\Index(columns: ['status'])]
#[ORM\Index(columns: ['created_at'])]
#[ORM\Index(columns: ['served_at'])]
class OrderItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var Collection<int, OrderIngredient> */
    #[ORM\OneToMany(targetEntity: OrderIngredient::class, mappedBy: 'orderItem')]
    private Collection $ingredients;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'items')]
        #[ORM\JoinColumn(name: 'order_id', nullable: false)]
        public readonly CustomerOrder $order,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'dish_id', nullable: false)]
        public Dish $dish,
        #[ORM\Column]
        public string $dishNameSnapshot,
        #[ORM\Column]
        public int $quantity,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 2)]
        public string $unitPrice,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8)]
        public string $unitCost,
        #[ORM\Column(enumType: OrderItemStatus::class)]
        public OrderItemStatus $status,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'ordered_menu_id', nullable: true)]
        public ?OrderedMenu $orderedMenu = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $notes = null,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $servedAt = null,
    ) {
        $this->ingredients = new ArrayCollection();
        $order->getItems()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return Collection<int, OrderIngredient> */
    public function getIngredients(): Collection
    {
        return $this->ingredients;
    }
}
