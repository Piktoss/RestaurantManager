<?php

declare(strict_types=1);

namespace App\Tests\Order\Unit;

use App\Order\Enum\OrderItemStatus;
use App\Order\Service\ItemTransitionPolicy;
use App\Shared\Exception\BusinessRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ItemTransitionPolicyTest extends TestCase
{
    #[DataProvider('transitions')]
    public function testOnlyTheKitchenSequenceAndControlledCancellationArePermitted(OrderItemStatus $from, OrderItemStatus $to, bool $allowed): void
    {
        if ($allowed) {
            $this->expectNotToPerformAssertions();
        } else {
            $this->expectException(BusinessRuleViolation::class);
        }
        ItemTransitionPolicy::assertTransition($from, $to);
    }

    public static function transitions(): iterable
    {
        $allowed = [
            'PENDING/PREPARING', 'PREPARING/READY', 'READY/SERVED',
            'PENDING/CANCELLED', 'PREPARING/CANCELLED', 'READY/CANCELLED',
        ];
        foreach (OrderItemStatus::cases() as $from) {
            foreach (OrderItemStatus::cases() as $to) {
                $key = $from->value.'/'.$to->value;
                yield $key => [$from, $to, in_array($key, $allowed, true)];
            }
        }
    }

    #[DataProvider('cancellationDecisions')]
    public function testCancellationRequiresAUseDecisionAfterPreparationAndRejectsTerminalItems(OrderItemStatus $status, ?bool $decision, ?bool $expected): void
    {
        if ($expected === null) {
            $this->expectException(BusinessRuleViolation::class);
            ItemTransitionPolicy::inputsUsed($status, $decision);
        } else {
            self::assertSame($expected, ItemTransitionPolicy::inputsUsed($status, $decision));
        }
    }

    public static function cancellationDecisions(): iterable
    {
        foreach (OrderItemStatus::cases() as $status) {
            foreach ([null, false, true] as $decision) {
                $expected = match ($status) {
                    OrderItemStatus::Pending => $decision === true ? null : false,
                    OrderItemStatus::Preparing, OrderItemStatus::Ready => $decision,
                    OrderItemStatus::Served, OrderItemStatus::Cancelled => null,
                };
                yield $status->value.'/'.var_export($decision, true) => [$status, $decision, $expected];
            }
        }
    }
}
