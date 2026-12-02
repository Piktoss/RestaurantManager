<?php

declare(strict_types=1);

namespace App\Auth\Security;

use App\Auth\Entity\User;
use App\Auth\Enum\UserRole;
use App\Shared\Enum\Capability;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class BusinessPolicy
{
    public function allows(?User $actor, Capability $capability): bool
    {
        if ($actor === null || !$actor->isActive) {
            return false;
        }
        if ($actor->role === UserRole::Manager) {
            return true;
        }

        return match ($capability) {
            Capability::Production, Capability::Waste, Capability::Kitchen => $actor->role === UserRole::Chef,
            Capability::Orders, Capability::Serve, Capability::ViewBill => $actor->role === UserRole::Waiter,
            default => false,
        };
    }

    public function denyUnlessAllowed(?User $actor, Capability $capability): void
    {
        if (!$this->allows($actor, $capability)) {
            throw new AccessDeniedException('Cette opération ne vous est pas autorisée.');
        }
    }
}
