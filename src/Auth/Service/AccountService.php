<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Auth\Exception\AccountNotFound;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Repository\UserRepository;
use App\Auth\Security\EmployeeManagementPolicy;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AccountService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private IdentityLock $locks,
        private EmployeeManagementPolicy $policy,
    ) {
    }

    public function deactivate(User $actor, int $accountId): void
    {
        $this->entityManager->wrapInTransaction(function () use ($actor, $accountId): void {
            // All manager-count changes and initial bootstrap use the same lock.
            $this->locks->managerLifecycle();
            $manager = $actor->getId() === null ? null : $this->users->findLocked($actor->getId());
            $this->policy->denyUnlessAllowed($manager);
            $target = $this->users->findLocked($accountId) ?? throw new AccountNotFound();
            if ($target->isActive && $target->role === UserRole::Manager && $this->users->countActiveManagers() <= 1) {
                throw new IdentityConflict('Le dernier responsable actif ne peut pas être désactivé.');
            }

            $target->isActive = false;
        });
    }
}
