<?php

declare(strict_types=1);

namespace App\Purchasing\EventListener;

use App\Purchasing\Entity\Purchase;
use App\Purchasing\Entity\PurchaseItem;
use App\Purchasing\Enum\PurchaseStatus;
use App\Shared\Exception\BusinessRuleViolation;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::onFlush)]
final class ReceivedPurchaseGuard
{
    public function onFlush(OnFlushEventArgs $event): void
    {
        $uow = $event->getObjectManager()->getUnitOfWork();
        foreach ([...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions(), ...$uow->getScheduledEntityInsertions()] as $entity) {
            $purchase = match (true) {
                $entity instanceof Purchase => $entity,
                $entity instanceof PurchaseItem => $entity->purchase,
                default => null,
            };
            if ($purchase === null || $uow->isScheduledForInsert($purchase)) {
                continue;
            }
            // A line can be loaded without its parent. Initialize that proxy so
            // an empty original-data array cannot bypass the history guard.
            $event->getObjectManager()->initializeObject($purchase);
            $original = $uow->getOriginalEntityData($purchase);
            // onFlush follows computeChangeSet, which may already replace original
            // data with the new status. The change set preserves the prior value.
            $before = $uow->getEntityChangeSet($purchase)['status'][0] ?? $original['status'] ?? null;
            if (in_array($before, [PurchaseStatus::Received, PurchaseStatus::Received->value], true)) {
                throw new BusinessRuleViolation('Received purchases and their line snapshots are immutable.');
            }
        }
    }
}
