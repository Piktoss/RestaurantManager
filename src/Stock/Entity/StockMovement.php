<?php

declare(strict_types=1);

namespace App\Stock\Entity;

use App\Auth\Entity\User;
use App\Menu\Entity\Ingredient;
use App\Order\Entity\OrderIngredient;
use App\Purchasing\Entity\PurchaseItem;
use App\Stock\Enum\StockMovementType;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'stock_movement')]
#[ORM\Index(columns: ['type'])]
#[ORM\Index(columns: ['created_at'])]
class StockMovement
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
        #[ORM\JoinColumn(name: 'created_by_id', nullable: false)]
        public User $createdBy,
        #[ORM\Column(enumType: StockMovementType::class)]
        public StockMovementType $type,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $quantity,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8)]
        public string $unitCostSnapshot,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'production_batch_id', nullable: true)]
        public ?ProductionBatch $productionBatch = null,
        #[ORM\OneToOne]
        #[ORM\JoinColumn(name: 'purchase_item_id', nullable: true, unique: true)]
        public ?PurchaseItem $purchaseItem = null,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'order_ingredient_id', nullable: true)]
        public ?OrderIngredient $orderIngredient = null,
        #[ORM\OneToOne]
        #[ORM\JoinColumn(name: 'inventory_item_id', nullable: true, unique: true)]
        public ?InventoryItem $inventoryItem = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $reason = null,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
