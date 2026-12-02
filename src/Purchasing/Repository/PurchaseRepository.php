<?php

declare(strict_types=1);

namespace App\Purchasing\Repository;

use App\Purchasing\Entity\PurchaseItem;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class PurchaseRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<PurchaseItem> */
    public function lines(int $purchaseId): array
    {
        return $this->em->createQuery('SELECT line FROM '.PurchaseItem::class.' line WHERE IDENTITY(line.purchase) = :id ORDER BY line.id')
            ->setParameter('id', $purchaseId)->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    public function productWasUsed(int $id): bool
    {
        return (bool) $this->em->getConnection()->fetchOne('SELECT EXISTS(SELECT 1 FROM purchase_item WHERE product_id = ?)', [$id]);
    }
}
