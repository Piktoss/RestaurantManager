<?php

declare(strict_types=1);

namespace App\Auth\Security;

use App\Auth\Entity\User;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

#[AsEventListener(event: LoginSuccessEvent::class, dispatcher: 'security.event_dispatcher.main')]
final readonly class LoginSuccessListener
{
    public function __construct(private EntityManagerInterface $entityManager, private ClockInterface $clock)
    {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User) {
            $user->lastLoginAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $this->entityManager->flush();
        }
    }
}
