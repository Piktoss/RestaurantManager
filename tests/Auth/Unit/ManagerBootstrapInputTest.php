<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\CreateManagerInput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class ManagerBootstrapInputTest extends TestCase
{
    public function testManagerEmailAndNestedAccountDetailsAreValidated(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $account = new AccountDetailsInput('Nadia', 'Bennani', 'LongManagerPassword123!', 'LongManagerPassword123!');
        $valid = new CreateManagerInput(' MANAGER@EXAMPLE.TEST ', $account);
        self::assertSame('manager@example.test', $valid->email);
        self::assertCount(0, $validator->validate($valid));
        foreach (['', 'invalid', 'é@example.test', str_repeat('a', 250) . '@example.test'] as $email) {
            self::assertGreaterThan(0, count($validator->validate(new CreateManagerInput($email, $account))));
        }
        self::assertGreaterThan(0, count($validator->validate(new CreateManagerInput('a@b.test', new AccountDetailsInput('', 'B', 'short', 'different')))));
    }
}
