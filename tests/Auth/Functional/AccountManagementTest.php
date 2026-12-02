<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\Enum\UserRole;
use App\Tests\Auth\Support\IdentityWebTestCase;

final class AccountManagementTest extends IdentityWebTestCase
{
    public function testAnonymousCannotManageAccounts(): void
    {
        $client = $this->browser();
        $client->request('POST', '/auth/accounts/1/deactivate', ['role' => 'ROLE_MANAGER']);
        self::assertResponseRedirects('http://localhost/auth/login');
    }

    public function testChefAndWaiterCannotDeactivateOrForgeAnActor(): void
    {
        $manager = $this->staff();
        $this->staff(UserRole::Chef, 'chef@identity.test');
        $this->staff(UserRole::Waiter, 'waiter@identity.test');
        $client = $this->browser();
        foreach (['chef', 'waiter'] as $name) {
            $this->login($client, $name . '@identity.test');
            $client->request('POST', '/auth/accounts/' . $manager->getId() . '/deactivate', ['role' => 'ROLE_MANAGER', 'actorId' => $manager->getId(), '_csrf_token' => 'forged']);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/auth/management/csrf');
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(3, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user WHERE is_active'));
    }

    public function testManagerDeactivatesWithCsrfAndCannotDisableTheLastManager(): void
    {
        $manager = $this->staff();
        $employee = $this->staff(UserRole::Waiter, 'waiter@identity.test');
        $client = $this->browser();
        $this->login($client);
        $client->request('GET', '/auth/management/csrf');
        self::assertResponseIsSuccessful();
        $token = $this->json($client)['deactivateToken'];
        $client->request('POST', '/auth/accounts/' . $employee->getId() . '/deactivate');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/auth/accounts/' . $employee->getId() . '/deactivate', ['_csrf_token' => $token, 'actorId' => $employee->getId(), 'role' => 'ROLE_MANAGER']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('WAITER', $this->database()->fetchOne('SELECT role FROM app_user WHERE id = ?', [$employee->getId()]));
        self::assertFalse($this->database()->fetchOne('SELECT is_active FROM app_user WHERE id = ?', [$employee->getId()]));
        $client->request('POST', '/auth/accounts/' . $manager->getId() . '/deactivate', ['_csrf_token' => $token]);
        self::assertResponseStatusCodeSame(409);
        $client->request('POST', '/auth/accounts/999999/deactivate', ['_csrf_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }
}
