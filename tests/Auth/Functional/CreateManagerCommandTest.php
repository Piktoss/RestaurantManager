<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\Enum\UserRole;
use App\Tests\Auth\Support\HiddenQuestionHelper;
use App\Tests\Auth\Support\IdentityWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Tester\CommandTester;
use PHPUnit\Framework\Attributes\DataProvider;

final class CreateManagerCommandTest extends IdentityWebTestCase
{
    private function tester(): CommandTester
    {
        self::bootKernel();
        $command = (new Application(self::$kernel))->find('app:create-manager');
        self::assertFalse($command->getDefinition()->hasArgument('password'));
        self::assertFalse($command->getDefinition()->hasOption('password'));
        $command->setHelperSet(new HelperSet([new HiddenQuestionHelper()]));

        return new CommandTester($command);
    }

    private function arguments(string $email = 'bootstrap@identity.test'): array
    {
        return ['email' => $email, '--first-name' => 'Nadia', '--last-name' => 'Bennani'];
    }

    public function testExplicitInteractiveBootstrapCreatesAManagerWithoutPrintingSecrets(): void
    {
        $tester = $this->tester();
        $tester->setInputs([' LongManagerPassword123! ', ' LongManagerPassword123! ']);
        self::assertSame(0, $tester->execute($this->arguments(' BOOTSTRAP@IDENTITY.TEST ')));
        self::assertStringContainsString('Premier responsable créé.', $tester->getDisplay());
        self::assertStringNotContainsString('LongManagerPassword123!', $tester->getDisplay());
        self::assertSame('MANAGER', $this->database()->fetchOne('SELECT role FROM app_user'));
        $client = $this->browser();
        $this->login($client, 'bootstrap@identity.test', ' LongManagerPassword123! ');
        self::assertResponseIsSuccessful();
    }

    public function testNonInteractiveInvocationIsRejectedWithoutCreatingAnAccount(): void
    {
        $tester = $this->tester();
        self::assertSame(2, $tester->execute($this->arguments(), ['interactive' => false]));
        self::assertSame(0, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidBootstrapInputNeverPrintsThePassword(string $email, string $password, string $confirmation): void
    {
        $tester = $this->tester();
        $tester->setInputs([$password, $confirmation]);
        self::assertSame(2, $tester->execute($this->arguments($email)));
        self::assertStringNotContainsString($password, $tester->getDisplay());
        self::assertSame(0, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
    }

    public static function invalidInputs(): iterable
    {
        yield 'invalid email' => ['invalid', 'LongManagerPassword123!', 'LongManagerPassword123!'];
        yield 'short password' => ['manager@identity.test', 'too-short', 'too-short'];
        yield 'confirmation mismatch' => ['manager@identity.test', 'LongManagerPassword123!', 'different'];
    }

    public function testExistingStaffEmailCannotBePromotedByTheCommand(): void
    {
        $this->staff(UserRole::Waiter, 'bootstrap@identity.test');
        $tester = $this->tester();
        $tester->setInputs(['LongManagerPassword123!', 'LongManagerPassword123!']);
        self::assertSame(1, $tester->execute($this->arguments()));
        self::assertSame('WAITER', $this->database()->fetchOne('SELECT role FROM app_user'));
        self::assertStringNotContainsString('LongManagerPassword123!', $tester->getDisplay());
    }

    public function testInitializedInstallationRejectsBootstrap(): void
    {
        $this->staff();
        $tester = $this->tester();
        $tester->setInputs(['LongManagerPassword123!', 'LongManagerPassword123!']);
        self::assertSame(1, $tester->execute($this->arguments()));
        self::assertSame(1, (int) $this->database()->fetchOne('SELECT count(*) FROM app_user'));
    }
}
