<?php

declare(strict_types=1);

namespace App\Order\Service;

use App\Order\Enum\OrderItemStatus;
use App\Shared\Exception\BusinessRuleViolation;

final class ItemTransitionPolicy
{
    public static function assertTransition(OrderItemStatus $from, OrderItemStatus $to): void
    {
        $allowed = match ($from) {
            OrderItemStatus::Pending => [OrderItemStatus::Preparing, OrderItemStatus::Cancelled],
            OrderItemStatus::Preparing => [OrderItemStatus::Ready, OrderItemStatus::Cancelled],
            OrderItemStatus::Ready => [OrderItemStatus::Served, OrderItemStatus::Cancelled],
            default => [],
        };
        if (!in_array($to, $allowed, true)) {
            throw new BusinessRuleViolation('Invalid kitchen transition or terminal item.');
        }
    }

    public static function inputsUsed(OrderItemStatus $status, ?bool $decision): bool
    {
        self::assertTransition($status, OrderItemStatus::Cancelled);
        if ($status === OrderItemStatus::Pending) {
            if ($decision === true) {
                throw new BusinessRuleViolation('Pending cancellation releases unused ingredients.');
            }

            return false;
        }
        if ($decision === null) {
            throw new BusinessRuleViolation('A trusted kitchen decision about used inputs is required.');
        }

        return $decision;
    }
}
