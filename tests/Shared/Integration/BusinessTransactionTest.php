<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration;

use App\Auth\Enum\UserRole;
use App\Purchasing\Entity\Supplier;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Tests\Shared\Support\BusinessTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class BusinessTransactionTest extends BusinessTestCase
{
    public function testFailureRollsBackAllWritesAndNextOperationCanSucceed(): void
    {
        $manager = $this->staff();
        $transaction = self::getContainer()->get(BusinessTransaction::class);
        try {
            $transaction->run($manager, Capability::Purchasing, function (): void {
                $this->em()->persist(new Supplier('Must roll back'));
                $this->em()->flush();
                throw new BusinessRuleViolation('Expected failure');
            });
            self::fail('Failure required');
        } catch (BusinessRuleViolation) {
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM supplier'));
        }
        $transaction->run($manager, Capability::Purchasing, function (): void {
            $this->em()->persist(new Supplier('Committed'));
        });
        self::assertSame('Committed', $this->db()->fetchOne('SELECT name FROM supplier'));
    }

    public function testCallerCannotForgeRoleOrFlushUnrelatedManagedChanges(): void
    {
        $waiter = $this->staff(UserRole::Waiter);
        $waiter->role = UserRole::Manager;
        $this->expectException(AccessDeniedException::class);
        self::getContainer()->get(BusinessTransaction::class)->run($waiter, Capability::ManageCatalog, static function (): void {
            throw new \LogicException('Unauthorized callback must never run');
        });
    }

    public function testPreviouslyLoadedDeactivatedActorIsRejected(): void
    {
        $manager = $this->staff();
        $this->db()->executeStatement('UPDATE app_user SET is_active = false WHERE id = ?', [$manager->getId()]);
        $this->expectException(AccessDeniedException::class);
        self::getContainer()->get(BusinessTransaction::class)->run($manager, Capability::ManageCatalog, static fn () => null);
    }
}
