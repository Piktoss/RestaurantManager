<?php

declare(strict_types=1);

namespace App\Stock\EventListener;

use App\Shared\Exception\BusinessRuleViolation;
use App\Stock\Entity\ProductionBatch;
use App\Stock\Entity\StockMovement;
use App\Stock\Repository\StockRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::onFlush)]
final class ProductionHistoryGuard
{
    public function __construct(private readonly StockRepository $stock)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $em = $event->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof StockMovement && $entity->productionBatch?->getId() !== null
                && $this->stock->batchCompleted($entity->productionBatch->getId())) {
                throw new BusinessRuleViolation('A completed production batch cannot receive new movements.');
            }
        }
        foreach ([...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof ProductionBatch && $this->stock->batchCompleted($entity->getId())) {
                throw new BusinessRuleViolation('A recorded physical production batch is immutable.');
            }
        }
    }
}
