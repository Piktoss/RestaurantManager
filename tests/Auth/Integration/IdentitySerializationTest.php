<?php

declare(strict_types=1);

namespace App\Tests\Auth\Integration;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\LoginInput;
use App\Auth\Entity\User;
use App\Auth\Entity\UserInvitation;
use App\Auth\Enum\UserRole;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\SerializerInterface;

final class IdentitySerializationTest extends KernelTestCase
{
    public function testConfiguredSerializerExcludesStoredHashesAndPlaintextCredentials(): void
    {
        self::bootKernel();
        $serializer = self::getContainer()->get(SerializerInterface::class);
        $user = new User('Nadia', 'Test', 'manager@identity.test', 'stored-user-password-hash', UserRole::Manager);
        $invitation = new UserInvitation('staff@identity.test', UserRole::Chef, 'stored-invitation-token-hash', $user, new \DateTimeImmutable('+48 hours'));
        $details = new AccountDetailsInput('Salma', 'Test', 'NeverSerialize123!', 'NeverSerialize123!');
        $login = new LoginInput('manager@identity.test', 'NeverSerialize123!');

        foreach ([$user, $invitation, $details, $login] as $object) {
            $json = $serializer->serialize($object, 'json');
            foreach (['stored-user-password-hash', 'stored-invitation-token-hash', 'NeverSerialize123!', '"password"', '"passwordHash"', '"passwordConfirmation"', '"tokenHash"'] as $secret) {
                self::assertStringNotContainsString($secret, $json);
            }
        }
    }
}
