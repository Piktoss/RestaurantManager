<?php

declare(strict_types=1);

namespace App\Auth\Service;

final class InvitationToken
{
    public function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function isWellFormed(#[\SensitiveParameter] string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1;
    }

    public static function digest(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}
