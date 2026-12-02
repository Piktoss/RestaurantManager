<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AccountDetailsInput
{
    #[Assert\NotBlank(message: 'Le prénom est obligatoire.')]
    #[Assert\Length(max: 255, maxMessage: 'Le prénom est trop long.')]
    #[Assert\Regex(pattern: '/^[^\\p{C}]+$/uD', message: 'Le prénom est invalide.')]
    public string $firstName;

    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    #[Assert\Length(max: 255, maxMessage: 'Le nom est trop long.')]
    #[Assert\Regex(pattern: '/^[^\\p{C}]+$/uD', message: 'Le nom est invalide.')]
    public string $lastName;

    public function __construct(
        string $firstName,
        string $lastName,
        #[\SensitiveParameter]
        #[Ignore]
        #[Assert\NotBlank(message: 'Le mot de passe est obligatoire.')]
        #[Assert\Length(min: 12, max: 128, minMessage: 'Le mot de passe doit contenir au moins 12 caractères.', maxMessage: 'Le mot de passe est trop long.')]
        public string $password,
        #[\SensitiveParameter]
        #[Ignore]
        #[Assert\EqualTo(propertyPath: 'password', message: 'Les mots de passe ne correspondent pas.')]
        public string $passwordConfirmation,
    ) {
        $this->firstName = trim($firstName);
        $this->lastName = trim($lastName);
    }
}
