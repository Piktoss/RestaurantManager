<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\Entity\User;
use App\Auth\Service\IdentityView;
use App\Shared\Http\BrowserRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SecurityController extends AbstractController
{
    #[Route('/auth/login', name: 'auth_login', methods: ['GET', 'POST'])]
    public function login(Request $request, CsrfTokenManagerInterface $csrf, IdentityView $view): Response
    {
        if (BrowserRequest::acceptsHtml($request)) {
            if ($this->getUser() !== null) {
                return $this->redirectToRoute('app_home');
            }

            return $view->login($request);
        }
        return $this->json(['csrfToken' => $csrf->getToken('authenticate')->getValue()]);
    }

    #[Route('/auth/logout', name: 'auth_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the firewall.');
    }

    #[Route('/auth/session', name: 'auth_session', methods: ['GET'])]
    public function session(#[CurrentUser] User $user, CsrfTokenManagerInterface $csrf): JsonResponse
    {
        return $this->json([
            'id' => $user->getId(),
            'email' => $user->email,
            'roles' => $user->getRoles(),
            'logoutCsrfToken' => $csrf->getToken('logout')->getValue(),
        ]);
    }
}
