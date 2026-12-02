<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\InviteEmployeeInput;
use App\Auth\Entity\User;
use App\Auth\Security\EmployeeManagementVoter;
use App\Auth\Security\InvitationRateLimiter;
use App\Auth\Service\InvitationService;
use App\Auth\Service\InvitationPreview;
use App\Shared\Http\BrowserRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class InvitationController extends AbstractController
{
    #[Route('/auth/invitations', name: 'auth_invitation_create', methods: ['POST'])]
    #[IsGranted(EmployeeManagementVoter::MANAGE)]
    public function invite(Request $request, #[CurrentUser] User $actor, InvitationService $invitations, InvitationRateLimiter $limits): JsonResponse
    {
        $data = $request->request->all();
        $this->requireCsrf('invite_employee', $data);
        $limits->creation($actor->getId());
        $invitation = $invitations->invite($actor, new InviteEmployeeInput($this->text($data, 'email'), $this->text($data, 'role')));

        return $this->json(['message' => 'Invitation envoyée.', 'id' => $invitation->getId(), 'expiresAt' => $invitation->expiresAt->format(DATE_ATOM)], 201);
    }

    #[Route('/auth/invitations/{id}/revoke', name: 'auth_invitation_revoke', requirements: ['id' => '[1-9]\\d*'], methods: ['POST'])]
    #[IsGranted(EmployeeManagementVoter::MANAGE)]
    public function revoke(int $id, Request $request, #[CurrentUser] User $actor, InvitationService $invitations): Response
    {
        $this->requireCsrf('revoke_invitation', $request->request->all());
        $invitations->revoke($actor, $id);

        return new Response(status: 204);
    }

    #[Route('/auth/invitations/accept', name: 'auth_invitation_accept', methods: ['GET', 'POST'])]
    public function accept(Request $request, InvitationService $invitations, InvitationRateLimiter $limits, CsrfTokenManagerInterface $csrf): Response
    {
        if ($request->isMethod('GET')) {
            if (BrowserRequest::acceptsHtml($request)) {
                return $this->render('identity/invitation.html.twig', ['csrfToken' => $csrf->getToken('accept_invitation')->getValue()]);
            }
            return $this->json(['csrfToken' => $csrf->getToken('accept_invitation')->getValue()]);
        }

        $limits->acceptance($request->getClientIp() ?? 'unknown');
        $data = $request->request->all();
        $this->requireCsrf('accept_invitation', $data);
        $invitations->accept($this->text($data, 'token'), new AccountDetailsInput(
            $this->text($data, 'firstName'), $this->text($data, 'lastName'),
            $this->text($data, 'password'), $this->text($data, 'passwordConfirmation'),
        ));

        return $this->json(['message' => 'Compte activé. Connectez-vous.', 'login' => '/auth/login'], 201);
    }

    #[Route('/auth/invitations/preview', name: 'auth_invitation_preview', methods: ['POST'])]
    public function preview(Request $request, InvitationPreview $preview, InvitationRateLimiter $limits): JsonResponse
    {
        $limits->acceptance($request->getClientIp() ?? 'unknown');
        $data = $request->request->all();
        $this->requireCsrf('accept_invitation', $data);

        return $this->json($preview->read($this->text($data, 'token')));
    }

    private function text(#[\SensitiveParameter] array $data, string $key): string
    {
        if (!is_string($data[$key] ?? null)) {
            throw new BadRequestHttpException('Données invalides.');
        }

        return $data[$key];
    }

    private function requireCsrf(string $id, #[\SensitiveParameter] array $data): void
    {
        if (!is_string($data['_csrf_token'] ?? null) || !$this->isCsrfTokenValid($id, $data['_csrf_token'])) {
            throw new AccessDeniedHttpException('Jeton CSRF invalide.');
        }
    }
}
