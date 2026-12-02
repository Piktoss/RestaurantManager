<?php

declare(strict_types=1);

namespace App\Purchasing\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'purchase_item')]
#[ORM\UniqueConstraint(columns: ['purchase_id', 'product_id'])]
class PurchaseItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'items')]
        #[ORM\JoinColumn(name: 'purchase_id', nullable: false)]
        public readonly Purchase $purchase,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'product_id', nullable: false)]
        public PurchasedProduct $product,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $quantity,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 3)]
        public string $packageQuantitySnapshot,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 2)]
        public string $unitPrice,
    ) {
        $purchase->getItems()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
