<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Security\EmployeeManagementPolicy;
use App\Auth\Security\EmployeeManagementVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class AuthorizationTest extends TestCase
{
    public function testManagementPermissionsAreExplicitAndUnknownActionsAbstain(): void
    {
        $policy = new EmployeeManagementPolicy();
        $voter = new EmployeeManagementVoter($policy);
        self::assertFalse($policy->allows(null));
        foreach (UserRole::cases() as $role) {
            $user = new User('A', 'B', 'a@b.test', 'hash', $role);
            $token = new UsernamePasswordToken($user, 'main', ['ROLE_MANAGER', 'ROLE_CHEF', 'ROLE_WAITER']);
            self::assertSame($role === UserRole::Manager, $policy->allows($user));
            self::assertSame($role === UserRole::Manager ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [EmployeeManagementVoter::MANAGE]));
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['unsupported']));
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $user, [EmployeeManagementVoter::MANAGE]));
            $user->isActive = false;
            self::assertFalse($policy->allows($user));
        }
        $this->expectException(AccessDeniedException::class);
        $policy->denyUnlessAllowed(null);
    }
}
