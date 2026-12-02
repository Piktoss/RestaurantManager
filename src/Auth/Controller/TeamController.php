<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\DTO\InviteEmployeeInput;
use App\Auth\Entity\User;
use App\Auth\Repository\TeamViewRepository;
use App\Auth\Security\InvitationRateLimiter;
use App\Auth\Service\AccountService;
use App\Auth\Service\InvitationService;
use App\Shared\Form\ActionForms;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

#[IsGranted('ROLE_MANAGER')]
final class TeamController extends AbstractController
{
    #[Route('/gestion/equipe', name: 'team_index', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $actor, TeamViewRepository $team, InvitationService $invitations, AccountService $accounts, InvitationRateLimiter $limits, ActionForms $forms, FormHandler $handler): Response
    {
        $employees = $team->employees();
        $pending = $team->invitations();
        $invite = $forms->builder('invite_employee')
            ->add('email', EmailType::class, ['label' => 'Adresse e-mail professionnelle', 'constraints' => [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 255)]])
            ->add('role', ChoiceType::class, ['label' => 'Rôle', 'choices' => ['Chef de cuisine' => 'ROLE_CHEF', 'Serveur' => 'ROLE_WAITER']])->getForm();
        $operations = [[$invite, function (array $d) use ($actor, $invitations, $limits) {
            $limits->creation($actor->getId());

            return $invitations->invite($actor, new InviteEmployeeInput($d['email'], $d['role']));
        }]];
        $deactivate = $revoke = [];
        foreach ($employees as $employee) {
            if ($employee['is_active']) {
                $id = (int) $employee['id'];
                $deactivate[$id] = $forms->button('deactivate_'.$id);
                $operations[] = [$deactivate[$id], fn () => $accounts->deactivate($actor, $id)];
            }
        }
        foreach ($pending as $invitation) {
            if ($invitation['accepted_at'] === null && $invitation['revoked_at'] === null) {
                $id = (int) $invitation['id'];
                $revoke[$id] = $forms->button('revoke_'.$id);
                $operations[] = [$revoke[$id], fn () => $invitations->revoke($actor, $id)];
            }
        }
        $status = 200;
        foreach ($operations as [$form, $operation]) {
            $result = $handler->handle($request, $form, $operation);
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', $form === $invite ? 'L’invitation a été envoyée. Elle est valable 48 heures.' : 'L’équipe a été mise à jour.');

                return $this->redirectToRoute('team_index', [], 303);
            }
        }

        if ($request->isMethod('POST')) {
            // Mail may fail after commit: display the persisted invitation and allow revocation.
            $pending = $team->invitations();
            foreach ($pending as $invitation) {
                if ($invitation['accepted_at'] === null && $invitation['revoked_at'] === null && !isset($revoke[$invitation['id']])) {
                    $revoke[$invitation['id']] = $forms->button('revoke_'.$invitation['id']);
                }
            }
        }

        return $this->render('identity/team.html.twig', ['employees' => $employees, 'invitations' => $pending, 'inviteForm' => $invite, 'deactivateForms' => $deactivate, 'revokeForms' => $revoke], new Response(status: $status));
    }
}
