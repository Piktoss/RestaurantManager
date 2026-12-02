<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Security\BusinessPolicy;
use App\Shared\Enum\Capability;
use PHPUnit\Framework\TestCase;

final class BusinessPolicyTest extends TestCase
{
    public function testAllRoleCapabilitiesAndInactiveDenial(): void
    {
        $policy = new BusinessPolicy();
        foreach (UserRole::cases() as $role) {
            $user = new User('Test', 'User', 'test@example.com', '', $role);
            foreach (Capability::cases() as $capability) {
                $expected = $role === UserRole::Manager
                    || ($role === UserRole::Chef && in_array($capability, [Capability::Production, Capability::Waste, Capability::Kitchen], true))
                    || ($role === UserRole::Waiter && in_array($capability, [Capability::Orders, Capability::Serve, Capability::ViewBill], true));
                self::assertSame($expected, $policy->allows($user, $capability), $role->value.'/'.$capability->name);
                $user->isActive = false;
                self::assertFalse($policy->allows($user, $capability));
                $user->isActive = true;
                self::assertFalse($policy->allows(null, $capability));
            }
        }
    }
}
