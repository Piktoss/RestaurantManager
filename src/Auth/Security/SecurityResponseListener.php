<?php

declare(strict_types=1);

namespace App\Auth\Security;

use App\Auth\Exception\AccountNotFound;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Exception\InvalidIdentityInput;
use App\Auth\Exception\InvalidInvitation;
use App\Auth\Exception\InvitationDeliveryFailed;
use App\Shared\Http\BrowserRequest;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\LogoutException;

final class SecurityResponseListener
{
    public function __construct(private readonly ?Profiler $profiler = null)
    {
    }

    #[AsEventListener(priority: -1)]
    public function onException(ExceptionEvent $event): void
    {
        if (BrowserRequest::acceptsHtml($event->getRequest())) {
            $exception = $event->getThrowable();
            $mapped = match (true) {
                $exception instanceof LogoutException => new AccessDeniedHttpException('La déconnexion n’a pas pu être vérifiée. Actualisez la page.', $exception),
                $exception instanceof IdentityConflict => new ConflictHttpException('Cette action est incompatible avec l’état actuel du compte.', $exception),
                $exception instanceof AccountNotFound => new NotFoundHttpException('Compte introuvable.', $exception),
                $exception instanceof InvalidIdentityInput => new UnprocessableEntityHttpException('Vérifiez les informations saisies.', $exception),
                $exception instanceof InvalidInvitation => new BadRequestHttpException('Invitation invalide ou indisponible.', $exception),
                $exception instanceof InvitationDeliveryFailed => new ServiceUnavailableHttpException(null, 'L’invitation a été enregistrée, mais son e-mail n’a pas pu être envoyé.', $exception),
                default => null,
            };
            if ($mapped !== null) {
                $event->setThrowable($mapped);
            }

            return; // Symfony's HTML error renderer retains the real HTTP status.
        }
        $exception = $event->getThrowable();
        if (
            str_starts_with($event->getRequest()->getPathInfo(), '/auth/')
            && ($exception instanceof LogoutException || $exception instanceof AccessDeniedException || $exception instanceof AccessDeniedHttpException)
        ) {
            $event->setResponse(new JsonResponse(['message' => 'Accès refusé.'], 403));
        } elseif ($exception instanceof IdentityConflict || $exception instanceof AccountNotFound) {
            $event->setResponse(new JsonResponse(['message' => $exception->getMessage()], $exception instanceof AccountNotFound ? 404 : 409));
        } elseif ($exception instanceof InvalidIdentityInput) {
            $event->setResponse(new JsonResponse(['message' => $exception->getMessage(), 'errors' => $exception->errors], 422));
        } elseif ($exception instanceof InvalidInvitation) {
            $event->setResponse(new JsonResponse(['message' => $exception->getMessage()], 400));
        } elseif ($exception instanceof InvitationDeliveryFailed) {
            $event->setResponse(new JsonResponse(['message' => $exception->getMessage(), 'id' => $exception->invitationId], 503));
        } elseif (str_starts_with($event->getRequest()->getPathInfo(), '/auth/') && $exception instanceof BadRequestHttpException) {
            $event->setResponse(new JsonResponse(['message' => 'Données invalides.'], 400));
        } elseif ($exception instanceof TooManyRequestsHttpException) {
            $event->setResponse(new JsonResponse(['message' => 'Trop de tentatives. Réessayez plus tard.'], 429, $exception->getHeaders()));
        }
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        if (str_starts_with($event->getRequest()->getPathInfo(), '/auth/')) {
            // The request and mail collectors would otherwise persist passwords and raw tokens in dev profiles.
            $this->profiler?->disable();
            $headers = $event->getResponse()->headers;
            $headers->set('Cache-Control', 'no-store, private');
            $headers->set('Referrer-Policy', 'no-referrer');
            $headers->set('X-Content-Type-Options', 'nosniff');
            $headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }
    }
}
