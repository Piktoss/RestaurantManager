<?php

declare(strict_types=1);

namespace App\Auth\Repository;

use App\Auth\Entity\UserInvitation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<UserInvitation> */
final class UserInvitationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserInvitation::class);
    }

    /** @return list<UserInvitation> */
    public function pendingForEmail(string $email): array
    {
        return $this->findBy(['email' => $email, 'acceptedAt' => null, 'revokedAt' => null]);
    }

    public function findLocked(int $id): ?UserInvitation
    {
        return $this->createQueryBuilder('invitation')
            ->where('invitation.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }
}
