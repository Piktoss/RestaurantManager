<?php

declare(strict_types=1);

namespace App\Order\EventListener;

use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderedMenu;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Order\Repository\OrderRepository;
use App\Shared\Exception\BusinessRuleViolation;
use App\Stock\Entity\StockMovement;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;

#[AsDoctrineListener(event: Events::onFlush)]
final class OrderHistoryGuard
{
    public function __construct(private readonly OrderRepository $orders)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $em = $event->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ([...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions(), ...$uow->getScheduledEntityInsertions()] as $entity) {
            if ($entity instanceof RestaurantTable && !$uow->isScheduledForInsert($entity)
                && (isset($uow->getEntityChangeSet($entity)['number']) || $uow->isScheduledForDelete($entity))
                && $this->orders->tableHasClosedOrder($entity->getId())) {
                throw new BusinessRuleViolation('A table referenced by finalized bills cannot be renumbered or deleted.');
            }
            $item = match (true) {
                $entity instanceof OrderItem => $entity,
                $entity instanceof OrderIngredient => $entity->orderItem,
                $entity instanceof StockMovement => $entity->orderIngredient?->orderItem,
                default => null,
            };
            $order = match (true) {
                $entity instanceof CustomerOrder => $entity,
                $entity instanceof OrderedMenu => $entity->order,
                $item !== null => $item->order,
                default => null,
            };
            if ($order === null) {
                continue;
            }
            $em->initializeObject($order);
            if (!$uow->isScheduledForInsert($order) && in_array($this->before($uow, $order), [OrderStatus::Closed, OrderStatus::Closed->value, OrderStatus::Cancelled, OrderStatus::Cancelled->value], true)) {
                throw new BusinessRuleViolation('Closed/cancelled orders and all bill snapshots are immutable.');
            }
            if ($item !== null) {
                $em->initializeObject($item);
                if (!$uow->isScheduledForInsert($item) && in_array($this->before($uow, $item), [OrderItemStatus::Served, OrderItemStatus::Served->value, OrderItemStatus::Cancelled, OrderItemStatus::Cancelled->value], true)) {
                    throw new BusinessRuleViolation('Terminal item snapshots and consumption are immutable.');
                }
            }
            if (!$uow->isScheduledForInsert($entity)) {
                $immutable = match (true) {
                    $entity instanceof CustomerOrder => ['reference', 'table', 'waiter', 'createdAt'],
                    $entity instanceof OrderItem => ['dish', 'dishNameSnapshot', 'quantity', 'unitPrice', 'order', 'orderedMenu', 'createdAt'],
                    $entity instanceof OrderIngredient => ['orderItem', 'ingredient', 'quantity'],
                    $entity instanceof OrderedMenu => array_keys($uow->getEntityChangeSet($entity)),
                    default => [],
                };
                if (array_intersect($immutable, array_keys($uow->getEntityChangeSet($entity))) !== []) {
                    throw new BusinessRuleViolation('Confirmed commercial and ingredient snapshots cannot be rewritten.');
                }
                if ($uow->isScheduledForDelete($entity) && ($entity instanceof OrderItem || $entity instanceof OrderedMenu || $entity instanceof OrderIngredient)) {
                    throw new BusinessRuleViolation('Cancel confirmed items instead of deleting their snapshots.');
                }
            }
        }
    }

    private function before(UnitOfWork $uow, object $entity): mixed
    {
        return $uow->getEntityChangeSet($entity)['status'][0] ?? $uow->getOriginalEntityData($entity)['status'] ?? null;
    }
}
