<?php

declare(strict_types=1);

namespace App\Tests\Auth\Support;

use App\Auth\Repository\UserInvitationRepository;
use App\Auth\Repository\UserRepository;
use App\Auth\Security\EmployeeManagementPolicy;
use App\Auth\Service\IdentityInputValidator;
use App\Auth\Service\IdentityLock;
use App\Auth\Service\InvitationMailer;
use App\Auth\Service\InvitationService;
use App\Auth\Service\InvitationToken;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

abstract class InvitationTestCase extends IdentityWebTestCase
{
    protected TestMailer $mailer;
    protected MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailer = new TestMailer();
        $this->clock = new MockClock('2026-12-02T12:00:00Z');
    }

    protected function invitations(): InvitationService
    {
        return new InvitationService(
            $this->entityManager(),
            self::getContainer()->get(UserRepository::class),
            self::getContainer()->get(UserInvitationRepository::class),
            self::getContainer()->get(IdentityLock::class),
            new EmployeeManagementPolicy(),
            self::getContainer()->get(IdentityInputValidator::class),
            new InvitationToken(),
            $this->clock,
            self::getContainer()->get(UserPasswordHasherInterface::class),
            new InvitationMailer($this->mailer, 'https://restaurant.example', 'staff@restaurant.example'),
        );
    }
}
