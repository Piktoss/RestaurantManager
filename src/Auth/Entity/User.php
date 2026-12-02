<?php

declare(strict_types=1);

namespace App\Auth\Entity;

use App\Auth\Enum\UserRole;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $firstName,
        #[ORM\Column]
        public string $lastName,
        #[ORM\Column(unique: true)]
        public string $email,
        #[ORM\Column(name: 'password')]
        public string $passwordHash,
        #[ORM\Column(enumType: UserRole::class)]
        public UserRole $role,
        #[ORM\Column]
        public bool $isActive = true,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $lastLoginAt = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
