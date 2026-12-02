<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Shared\Exception\RecordNotFound;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DomainExceptionListener
{
    #[AsEventListener(priority: 4)]
    public function onException(ExceptionEvent $event): void
    {
        if ($event->getThrowable() instanceof RecordNotFound) {
            $event->setThrowable(new NotFoundHttpException('Élément introuvable.', $event->getThrowable()));
        }
    }
}
