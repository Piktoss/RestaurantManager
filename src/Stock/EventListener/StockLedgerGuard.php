<?php

declare(strict_types=1);

namespace App\Stock\EventListener;

use App\Shared\Exception\BusinessRuleViolation;
use App\Stock\Entity\StockMovement;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::onFlush)]
final class StockLedgerGuard
{
    public function onFlush(OnFlushEventArgs $event): void
    {
        $uow = $event->getObjectManager()->getUnitOfWork();
        foreach ([...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof StockMovement) {
                throw new BusinessRuleViolation('Stock movements are append-only.');
            }
        }
    }
}
