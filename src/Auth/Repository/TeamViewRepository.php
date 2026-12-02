<?php

declare(strict_types=1);

namespace App\Auth\Repository;

use Doctrine\DBAL\Connection;

final readonly class TeamViewRepository
{
    public function __construct(private Connection $db)
    {
    }

    public function employees(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, first_name, last_name, email, role, is_active, last_login_at FROM app_user ORDER BY role, first_name, last_name');
    }

    public function invitations(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, email, role, created_at, expires_at, accepted_at, revoked_at FROM user_invitation ORDER BY created_at DESC, id DESC LIMIT 100');
    }
}
