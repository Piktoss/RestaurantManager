<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\Entity\User;
use App\Auth\Security\EmployeeManagementVoter;
use App\Auth\Service\AccountService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(EmployeeManagementVoter::MANAGE)]
final class AccountController extends AbstractController
{
    #[Route('/auth/management/csrf', name: 'auth_management_csrf', methods: ['GET'])]
    public function csrf(CsrfTokenManagerInterface $csrf): JsonResponse
    {
        return $this->json([
            'deactivateToken' => $csrf->getToken('deactivate_account')->getValue(),
            'inviteToken' => $csrf->getToken('invite_employee')->getValue(),
            'revokeToken' => $csrf->getToken('revoke_invitation')->getValue(),
        ]);
    }

    #[Route('/auth/accounts/{id}/deactivate', name: 'auth_account_deactivate', requirements: ['id' => '[1-9]\\d*'], methods: ['POST'])]
    public function deactivate(int $id, Request $request, #[CurrentUser] User $actor, AccountService $accounts): Response
    {
        $data = $request->request->all();
        if (!is_string($data['_csrf_token'] ?? null) || !$this->isCsrfTokenValid('deactivate_account', $data['_csrf_token'])) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $accounts->deactivate($actor, $id);

        return new Response(status: 204);
    }
}
