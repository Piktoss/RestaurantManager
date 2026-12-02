<?php

declare(strict_types=1);

namespace App\Tests\Auth\Integration;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\InviteEmployeeInput;
use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Exception\InvalidInvitation;
use App\Auth\Exception\InvitationDeliveryFailed;
use App\Auth\Service\IdentityLock;
use App\Tests\Auth\Support\ConcurrentOperations;
use App\Tests\Auth\Support\InvitationTestCase;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class InvitationTest extends InvitationTestCase
{
    use ConcurrentOperations;

    private function details(): AccountDetailsInput
    {
        return new AccountDetailsInput('Salma', 'Idrissi', 'LongStaffPassword123!', 'LongStaffPassword123!');
    }

    public function testInviteAndAcceptCreateTheAssignedActiveAccountAtomically(): void
    {
        $manager = $this->staff();
        $service = $this->invitations();
        $invitation = $service->invite($manager, new InviteEmployeeInput(' CHEF@IDENTITY.TEST ', 'ROLE_CHEF'));
        $token = $this->mailer->token();
        $record = $this->database()->fetchAssociative('SELECT * FROM user_invitation');
        self::assertSame(hash('sha256', $token), $record['token_hash']);
        self::assertStringNotContainsString($token, json_encode($record));
        self::assertSame('chef@identity.test', $record['email']);
        self::assertSame('CHEF', $record['role']);
        self::assertSame(48 * 3600, $invitation->expiresAt->getTimestamp() - $invitation->createdAt->getTimestamp());
        $service->accept($token, $this->details());
        $this->entityManager()->clear();
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => 'chef@identity.test']);
        self::assertSame(UserRole::Chef, $user->role);
        self::assertTrue($user->isActive);
        self::assertSame('Salma', $user->firstName);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $this->details()->password));
        self::assertNotSame($this->details()->password, $user->getPassword());
        self::assertSame($user->getId(), $this->database()->fetchOne('SELECT accepted_by_id FROM user_invitation'));
        self::assertSame('2026-12-02 12:00:00+00', $this->database()->fetchOne('SELECT accepted_at FROM user_invitation'));
        self::assertNull($user->lastLoginAt);
    }

    #[DataProvider('invalidStates')]
    public function testInvalidInvitationStatesHaveOneSafeFailure(string $state): void
    {
        $manager = $this->staff();
        $service = $this->invitations();
        $invitation = $service->invite($manager, new InviteEmployeeInput('staff@identity.test', 'ROLE_WAITER'));
        $token = $this->mailer->token();
        match ($state) {
            'expired' => $this->clock->modify('+48 hours'),
            'revoked' => $service->revoke($manager, $invitation->getId()),
            'accepted' => $service->accept($token, $this->details()),
            'duplicate' => $this->staff(UserRole::Chef, 'staff@identity.test'),
            'manager-role' => $this->database()->executeStatement("UPDATE user_invitation SET role = 'MANAGER'"),
            'invalid-email' => $this->database()->executeStatement("UPDATE user_invitation SET email = 'invalid'"),
            'future' => $this->clock->modify('-1 second'),
            'malformed' => $token = 'bad-token',
            'unknown' => $token = str_repeat('a', 43),
        };
        $before = (int) $this->database()->fetchOne('SELECT count(*) FROM app_user');
        try {
            $service->accept($token, $this->details());
            self::fail('Invalid invitation must fail.');
        } catch (InvalidInvitation $error) {
            self::assertSame('Invitation invalide ou indisponible.', $error->getMessage());
            self::assertSame($before, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
        }
    }

    public static function invalidStates(): iterable
    {
        foreach (['expired', 'revoked', 'accepted', 'duplicate', 'manager-role', 'invalid-email', 'future', 'malformed', 'unknown'] as $state) {
            yield $state => [$state];
        }
    }

    public function testResendRevokesTheOldTokenAndKeepsBothRecords(): void
    {
        $manager = $this->staff();
        $service = $this->invitations();
        $first = $service->invite($manager, new InviteEmployeeInput('staff@identity.test', 'ROLE_CHEF'));
        $second = $service->invite($manager, new InviteEmployeeInput(' STAFF@IDENTITY.TEST ', 'ROLE_WAITER'));
        self::assertNotSame($first->tokenHash, $second->tokenHash);
        self::assertNotNull($first->revokedAt);
        self::assertSame(2, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation'));
        $service->accept($this->mailer->token(1), $this->details());
        self::assertSame('WAITER', $this->database()->fetchOne("SELECT role FROM app_user WHERE email = 'staff@identity.test'"));
        $this->expectException(InvalidInvitation::class);
        $service->accept($this->mailer->token(0), $this->details());
    }

    public function testRegisteredEmailCannotBeInvited(): void
    {
        $manager = $this->staff();
        $this->expectException(IdentityConflict::class);
        $this->invitations()->invite($manager, new InviteEmployeeInput(' MANAGER@IDENTITY.TEST ', 'ROLE_CHEF'));
    }

    public function testMailRunsAfterCommitAndAfterEmailLocksAreReleased(): void
    {
        $manager = $this->staff();
        $database = $this->database();
        $this->mailer->beforeSend = function () use ($database): void {
            self::assertFalse($database->isTransactionActive());
            $observer = DriverManager::getConnection($database->getParams());
            try {
                self::assertSame(1, (int) $observer->fetchOne('SELECT count(*) FROM user_invitation'));
                $observer->beginTransaction();
                self::assertTrue($observer->fetchOne("SELECT pg_try_advisory_xact_lock(33704, hashtext('staff@identity.test'))"));
                $observer->rollBack();
            } finally {
                $observer->close();
            }
        };
        $this->invitations()->invite($manager, new InviteEmployeeInput('staff@identity.test', 'ROLE_WAITER'));
        self::assertCount(1, $this->mailer->messages);
    }

    public function testMailFailureLeavesAnAuditableResendableInvitation(): void
    {
        $manager = $this->staff();
        $service = $this->invitations();
        $this->mailer->fail = true;
        try {
            $service->invite($manager, new InviteEmployeeInput('staff@identity.test', 'ROLE_WAITER'));
            self::fail('Delivery failure must not report success.');
        } catch (InvitationDeliveryFailed $error) {
            self::assertGreaterThan(0, $error->invitationId);
            self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation WHERE accepted_at IS NULL AND revoked_at IS NULL'));
        }
        $this->mailer->fail = false;
        $service->invite($manager, new InviteEmployeeInput('staff@identity.test', 'ROLE_WAITER'));
        self::assertSame(2, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation'));
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM user_invitation WHERE revoked_at IS NOT NULL'));
    }

    public function testAcceptedInvitationsCannotBeRevokedAndRepeatedRevocationIsIdempotent(): void
    {
        $manager = $this->staff();
        $service = $this->invitations();
        $revoked = $service->invite($manager, new InviteEmployeeInput('revoked@identity.test', 'ROLE_CHEF'));
        $service->revoke($manager, $revoked->getId());
        $revocationTime = $revoked->revokedAt;
        $this->clock->modify('+1 hour');
        $service->revoke($manager, $revoked->getId());
        self::assertEquals($revocationTime, $revoked->revokedAt);
        $accepted = $service->invite($manager, new InviteEmployeeInput('accepted@identity.test', 'ROLE_CHEF'));
        $service->accept($this->mailer->token(1), $this->details());
        $this->expectException(IdentityConflict::class);
        $service->revoke($manager, $accepted->getId());
    }

    public function testAcceptanceFailureRollsBackBothTheUserAndTokenConsumption(): void
    {
        $manager = $this->staff();
        $service = $this->invitations();
        $service->invite($manager, new InviteEmployeeInput('staff@identity.test', 'ROLE_WAITER'));
        $db = $this->database();
        $db->executeStatement("CREATE FUNCTION pg_temp.reject_identity_acceptance() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''simulated unique conflict'' USING ERRCODE = ''23505''; END'");
        $db->executeStatement('CREATE TRIGGER test_reject_identity_acceptance BEFORE UPDATE OF accepted_at ON user_invitation FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_identity_acceptance()');
        try {
            try {
                $service->accept($this->mailer->token(), $this->details());
                self::fail('Injected commit failure must roll back the new user.');
            } catch (InvalidInvitation) {
                self::assertSame(1, (int) $db->fetchOne('SELECT count(*) FROM app_user'));
                self::assertNull($db->fetchOne('SELECT accepted_at FROM user_invitation'));
                self::assertNull($db->fetchOne('SELECT accepted_by_id FROM user_invitation'));
            }
        } finally {
            $db->executeStatement('DROP TRIGGER test_reject_identity_acceptance ON user_invitation');
        }
    }

    public function testConcurrentInvitesLeaveOnePendingInvitationAndRevokeTheOther(): void
    {
        $actor = $this->staff();
        $this->invitations()->invite($actor, new InviteEmployeeInput('staff@identity.test', 'ROLE_WAITER'));
        $database = $this->database();
        $database->beginTransaction();
        self::getContainer()->get(IdentityLock::class)->email('staff@identity.test');
        self::assertSame(['OK', 'OK'], $this->race($database, [
            ['operation' => 'invite', 'actor' => $actor->getId(), 'email' => ' STAFF@IDENTITY.TEST ', 'time' => $this->clock->now()->format(DATE_ATOM)],
            ['operation' => 'invite', 'actor' => $actor->getId(), 'email' => 'staff@identity.test', 'time' => $this->clock->now()->format(DATE_ATOM)],
        ]));
        self::assertSame(3, (int) $database->fetchOne('SELECT count(*) FROM user_invitation'));
        self::assertSame(1, (int) $database->fetchOne('SELECT count(*) FROM user_invitation WHERE revoked_at IS NULL AND accepted_at IS NULL'));
        self::assertSame(2, (int) $database->fetchOne('SELECT count(*) FROM user_invitation WHERE revoked_at IS NOT NULL'));
    }

    public function testConcurrentAcceptanceCreatesOnlyOneUser(): void
    {
        $actor = $this->staff();
        $this->invitations()->invite($actor, new InviteEmployeeInput('staff@identity.test', 'ROLE_CHEF'));
        $database = $this->database();
        $database->beginTransaction();
        self::getContainer()->get(IdentityLock::class)->email('staff@identity.test');
        $operation = ['operation' => 'accept', 'token' => $this->mailer->token(), 'time' => $this->clock->now()->format(DATE_ATOM)];
        self::assertSame(['INVALID', 'OK'], $this->race($database, [$operation, $operation]));
        self::assertSame(1, (int) $database->fetchOne("SELECT count(*) FROM app_user WHERE email = 'staff@identity.test'"));
        self::assertSame(1, (int) $database->fetchOne('SELECT count(*) FROM user_invitation WHERE accepted_at IS NOT NULL AND accepted_by_id IS NOT NULL'));
    }
}
