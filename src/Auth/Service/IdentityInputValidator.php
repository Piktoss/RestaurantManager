<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Exception\InvalidIdentityInput;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class IdentityInputValidator
{
    public function __construct(private ValidatorInterface $validator)
    {
    }

    public function validate(#[\SensitiveParameter] object $input): void
    {
        $errors = [];
        foreach ($this->validator->validate($input) as $violation) {
            $errors[$violation->getPropertyPath()] = $violation->getMessage();
        }
        if ($errors !== []) {
            throw new InvalidIdentityInput($errors);
        }
    }
}
