<?php

declare(strict_types=1);

namespace App\Tests\Auth\Integration;

use App\Auth\Entity\UserInvitation;
use App\Auth\Enum\UserRole;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Service\AccountService;
use App\Auth\Service\IdentityLock;
use App\Tests\Auth\Support\ConcurrentOperations;
use App\Tests\Auth\Support\IdentityWebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class AccountManagementTest extends IdentityWebTestCase
{
    use ConcurrentOperations;

    public function testDeactivationPreservesHistoricalReferences(): void
    {
        $actor = $this->staff();
        $target = $this->staff(UserRole::Waiter, 'waiter@identity.test');
        $created = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $invitation = new UserInvitation($target->email, $target->role, hash('sha256', 'historical'), $actor, $created->modify('+48 hours'), $target, $created, $created->modify('+1 hour'));
        $this->entityManager()->persist($invitation);
        $this->entityManager()->flush();
        self::getContainer()->get(AccountService::class)->deactivate($actor, $target->getId());
        self::assertSame($target->getId(), $this->database()->fetchOne('SELECT accepted_by_id FROM user_invitation'));
        self::assertSame(2, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
        self::assertFalse($this->database()->fetchOne('SELECT is_active FROM app_user WHERE id = ?', [$target->getId()]));
    }

    public function testServiceRejectsAStaleInactiveManager(): void
    {
        $actor = $this->staff();
        $target = $this->staff(UserRole::Chef, 'chef@identity.test');
        $this->database()->executeStatement('UPDATE app_user SET is_active = false WHERE id = ?', [$actor->getId()]);
        $this->expectException(AccessDeniedException::class);
        self::getContainer()->get(AccountService::class)->deactivate($actor, $target->getId());
    }

    public function testLastActiveManagerIsPreserved(): void
    {
        $actor = $this->staff();
        try {
            self::getContainer()->get(AccountService::class)->deactivate($actor, $actor->getId());
            self::fail('Last manager must remain active.');
        } catch (IdentityConflict) {
            self::assertSame(1, (int) $this->database()->fetchOne("SELECT count(*) FROM app_user WHERE is_active AND role = 'MANAGER'"));
        }
    }

    public function testConcurrentManagerDeactivationLeavesOneActiveManager(): void
    {
        $first = $this->staff();
        $second = $this->staff(email: 'second@identity.test');
        $database = $this->database();
        $database->beginTransaction();
        self::getContainer()->get(IdentityLock::class)->managerLifecycle();
        self::assertSame(['CONFLICT', 'OK'], $this->race($database, [
            ['operation' => 'deactivate', 'actor' => $first->getId(), 'target' => $first->getId()],
            ['operation' => 'deactivate', 'actor' => $second->getId(), 'target' => $second->getId()],
        ]));
        self::assertSame(1, (int) $database->fetchOne("SELECT count(*) FROM app_user WHERE is_active AND role = 'MANAGER'"));
    }
}
