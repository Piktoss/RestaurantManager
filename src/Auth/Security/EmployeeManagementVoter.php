<?php

declare(strict_types=1);

namespace App\Auth\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class EmployeeManagementVoter extends Voter
{
    public const MANAGE = 'AUTH_MANAGE_EMPLOYEES';

    public function __construct(private readonly EmployeeManagementPolicy $policy)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::MANAGE && $subject === null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        return $this->policy->allows($token->getUser());
    }
}
