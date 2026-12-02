<?php

declare(strict_types=1);

namespace App\Auth\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class InvitationRateLimiter
{
    public function __construct(
        #[Autowire(service: 'limiter.invitation_create')]
        private RateLimiterFactoryInterface $creation,
        #[Autowire(service: 'limiter.invitation_accept')]
        private RateLimiterFactoryInterface $acceptance,
    ) {
    }

    public function creation(int $actorId): void
    {
        $this->consume($this->creation, (string) $actorId);
    }

    public function acceptance(string $clientIp): void
    {
        $this->consume($this->acceptance, $clientIp);
    }

    private function consume(RateLimiterFactoryInterface $factory, string $key): void
    {
        $limit = $factory->create($key)->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Trop de tentatives. Réessayez plus tard.');
        }
    }
}
