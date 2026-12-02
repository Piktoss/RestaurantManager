<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Auth\Service\EmailAddress;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateManagerInput
{
    #[Assert\NotBlank(message: 'L’adresse e-mail est obligatoire.')]
    #[Assert\Email(message: 'L’adresse e-mail est invalide.')]
    #[Assert\Length(max: 255, maxMessage: 'L’adresse e-mail est trop longue.')]
    #[Assert\Regex(pattern: '/^[\\x21-\\x7E]+$/D', message: 'L’adresse e-mail est invalide.')]
    public string $email;

    public function __construct(
        string $email,
        #[Assert\Valid]
        public AccountDetailsInput $account,
    ) {
        $this->email = EmailAddress::normalize($email);
    }
}
