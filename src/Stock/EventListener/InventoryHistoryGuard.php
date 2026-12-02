<?php

declare(strict_types=1);

namespace App\Stock\EventListener;

use App\Shared\Exception\BusinessRuleViolation;
use App\Stock\Entity\Inventory;
use App\Stock\Entity\InventoryItem;
use App\Stock\Enum\InventoryStatus;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::onFlush)]
final class InventoryHistoryGuard
{
    public function onFlush(OnFlushEventArgs $event): void
    {
        $em = $event->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ([...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions(), ...$uow->getScheduledEntityInsertions()] as $entity) {
            $inventory = match (true) {
                $entity instanceof Inventory => $entity,
                $entity instanceof InventoryItem => $entity->inventory,
                default => null,
            };
            if ($inventory === null || $uow->isScheduledForInsert($inventory)) {
                continue;
            }
            $em->initializeObject($inventory);
            $before = $uow->getEntityChangeSet($inventory)['status'][0] ?? $uow->getOriginalEntityData($inventory)['status'] ?? null;
            if (in_array($before, [InventoryStatus::Validated, InventoryStatus::Validated->value], true)) {
                throw new BusinessRuleViolation('Validated inventories and their counts are immutable.');
            }
        }
    }
}
