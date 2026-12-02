<?php

declare(strict_types=1);

namespace App\Auth\Entity;

use App\Auth\Enum\UserRole;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_invitation')]
#[ORM\Index(columns: ['email'])]
#[ORM\Index(columns: ['expires_at'])]
class UserInvitation
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $email,
        #[ORM\Column(enumType: UserRole::class)]
        public UserRole $role,
        #[ORM\Column(unique: true)]
        public string $tokenHash,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'invited_by_id', nullable: false)]
        public User $invitedBy,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $expiresAt,
        #[ORM\OneToOne]
        #[ORM\JoinColumn(name: 'accepted_by_id', nullable: true, unique: true)]
        public ?User $acceptedBy = null,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $acceptedAt = null,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?DateTimeImmutable $revokedAt = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
