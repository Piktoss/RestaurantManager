<?php

declare(strict_types=1);

namespace App\Auth\Entity;

use App\Auth\Enum\UserRole;
use App\Auth\Repository\UserRepository;
use App\Auth\Service\EmailAddress;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Ignore;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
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
        #[Ignore]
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
        $this->email = EmailAddress::normalize($email);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        return ['ROLE_' . $this->role->value];
    }

    #[Ignore]
    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function eraseCredentials(): void
    {
        // Plaintext credentials are never kept on this entity.
    }

    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->isActive
            && $this->isActive === $user->isActive
            && $this->id === $user->id
            && $this->email === $user->email
            && $this->role === $user->role
            && (hash_equals($this->passwordHash, $user->passwordHash)
                || hash_equals($this->passwordHash, hash('crc32c', $user->passwordHash)));
    }

    public function __serialize(): array
    {
        $data = (array) $this;
        $data['passwordHash'] = hash('crc32c', $this->passwordHash);

        return $data;
    }
}
