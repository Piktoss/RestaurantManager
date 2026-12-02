<?php

declare(strict_types=1);

namespace App\Auth\Security;

use App\Auth\Service\IdentityView;
use App\Shared\Http\BrowserRequest;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

final class AuthenticationHandler implements AuthenticationSuccessHandlerInterface, AuthenticationFailureHandlerInterface
{
    public function __construct(private readonly IdentityView $view)
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        if (BrowserRequest::acceptsHtml($request)) {
            // A fixed internal landing prevents user-controlled open redirects.
            $request->getSession()->remove('_security.main.target_path');

            return new RedirectResponse('/', 303);
        }
        return new JsonResponse(['message' => 'Connexion réussie.', 'session' => '/auth/session']);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            if (BrowserRequest::acceptsHtml($request)) {
                return $this->view->login($request, 'Trop de tentatives. Patientez une minute avant de réessayer.', 429, ['Retry-After' => '60']);
            }
            return new JsonResponse(['message' => 'Trop de tentatives. Réessayez plus tard.'], 429, ['Retry-After' => '60']);
        }

        return BrowserRequest::acceptsHtml($request)
            ? $this->view->login($request, 'Adresse e-mail ou mot de passe incorrect.', 401)
            : new JsonResponse(['message' => 'Identifiants invalides.'], 401);
    }
}
