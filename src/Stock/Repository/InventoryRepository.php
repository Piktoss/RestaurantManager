<?php

declare(strict_types=1);

namespace App\Stock\Repository;

use App\Stock\Entity\InventoryItem;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class InventoryRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<InventoryItem> */
    public function lines(int $inventoryId): array
    {
        return $this->em->createQuery('SELECT line FROM '.InventoryItem::class.' line WHERE IDENTITY(line.inventory) = :id ORDER BY line.id')
            ->setParameter('id', $inventoryId)->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    public function movementSince(int $ingredientId, DateTimeImmutable $snapshotAt): bool
    {
        // TIMESTAMP(0) cannot order equal-second writes; fail conservatively.
        return (bool) $this->em->getConnection()->fetchOne('SELECT EXISTS(SELECT 1 FROM stock_movement WHERE ingredient_id = ? AND created_at >= ?::timestamptz)',
            [$ingredientId, $snapshotAt->format('Y-m-d H:i:sP')]);
    }
}
