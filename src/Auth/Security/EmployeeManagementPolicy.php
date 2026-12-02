<?php

declare(strict_types=1);

namespace App\Auth\Security;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

final class EmployeeManagementPolicy
{
    public function allows(?UserInterface $user): bool
    {
        return $user instanceof User && $user->isActive && $user->role === UserRole::Manager;
    }

    public function denyUnlessAllowed(?UserInterface $user): void
    {
        if (!$this->allows($user)) {
            throw new AccessDeniedException('Accès refusé.');
        }
    }
}
