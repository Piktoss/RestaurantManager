<?php

declare(strict_types=1);

namespace App\Order\Entity;

use App\Menu\Entity\Menu;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ordered_menu')]
class OrderedMenu
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'orderedMenus')]
        #[ORM\JoinColumn(name: 'order_id', nullable: false)]
        public readonly CustomerOrder $order,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'menu_id', nullable: false)]
        public Menu $menu,
        #[ORM\Column]
        public string $menuNameSnapshot,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 2)]
        public string $sellingPrice,
    ) {
        $order->getOrderedMenus()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
