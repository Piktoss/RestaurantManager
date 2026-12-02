<?php

declare(strict_types=1);

namespace App\Order\Controller;

use App\Auth\Entity\User;
use App\Order\Repository\OperationsViewRepository;
use App\Order\Service\OrderItemWorkflow;
use App\Shared\Form\ActionForms;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_MANAGER') or is_granted('ROLE_CHEF')"))]
final class KitchenController extends AbstractController
{
    #[Route('/cuisine', name: 'kitchen_board', methods: ['GET', 'POST'])]
    #[Route('/cuisine/fragment', name: 'kitchen_fragment', methods: ['GET'])]
    public function board(Request $request, #[CurrentUser] User $actor, OperationsViewRepository $operations, OrderItemWorkflow $workflow, ActionForms $forms, FormHandler $handler): Response
    {
        $tickets = $operations->tickets();
        $ticketForms = [];
        $status = 200;
        foreach ($tickets as $ticket) {
            $action = match ($ticket['status']) {'PENDING' => 'start', 'PREPARING' => 'ready', default => null};
            if ($action === null) {
                continue;
            }
            $item = (int) $ticket['id'];
            $form = $forms->button('kitchen_'.$action.'_'.$item, $this->generateUrl('kitchen_board'));
            $ticketForms[$item] = $form;
            $result = $handler->handle($request, $form, fn () => $workflow->{$action}($actor, $item));
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', $action === 'start' ? 'La préparation a commencé.' : 'Le plat est prêt à être servi.');

                return $this->redirectToRoute('kitchen_board', [], 303);
            }
        }
        $fragment = $request->attributes->get('_route') === 'kitchen_fragment';

        return $this->render($fragment ? 'order/_board.html.twig' : 'order/kitchen.html.twig', ['tickets' => $tickets, 'ticketForms' => $ticketForms], new Response(status: $status, headers: $fragment ? ['X-Maison-Fragment' => 'kitchen'] : []));
    }
}
