<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Auth\Service\EmailAddress;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class LoginInput
{
    #[Assert\NotBlank(message: 'L’adresse e-mail est obligatoire.')]
    #[Assert\Email(message: 'L’adresse e-mail est invalide.')]
    #[Assert\Length(max: 255, maxMessage: 'L’adresse e-mail est trop longue.')]
    #[Assert\Regex(pattern: '/^[\\x21-\\x7E]+$/D', message: 'L’adresse e-mail est invalide.')]
    public string $email;

    public function __construct(
        string $email,
        #[\SensitiveParameter]
        #[Ignore]
        #[Assert\NotBlank(message: 'Le mot de passe est obligatoire.')]
        #[Assert\Length(max: 4096, maxMessage: 'Le mot de passe est trop long.')]
        public string $password,
    ) {
        $this->email = EmailAddress::normalize($email);
    }
}
