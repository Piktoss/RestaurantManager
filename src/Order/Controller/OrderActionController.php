<?php

declare(strict_types=1);

namespace App\Order\Controller;

use App\Auth\Entity\User;
use App\Order\Repository\OrderRepository;
use App\Order\Service\OrderItemWorkflow;
use App\Order\Service\OrderService;
use App\Shared\Form\ActionForms;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_MANAGER') or is_granted('ROLE_WAITER')"))]
final class OrderActionController extends AbstractController
{
    #[Route('/commandes/{id}/articles/{item}/servir', name: 'order_item_serve', requirements: ['id' => '\d+', 'item' => '\d+'], methods: ['POST'])]
    public function serve(int $id, int $item, Request $request, #[CurrentUser] User $actor, OrderRepository $orders, OrderItemWorkflow $workflow, ActionForms $forms, FormHandler $handler): Response
    {
        if ($orders->orderIdForItem($item) !== $id) {
            throw $this->createNotFoundException();
        }

        return $this->perform($id, 'serve_'.$item, $request, fn () => $workflow->serve($actor, $item), $forms, $handler);
    }

    #[Route('/commandes/{id}/articles/{item}/annuler', name: 'order_item_cancel', requirements: ['id' => '\d+', 'item' => '\d+'], methods: ['POST'])]
    public function cancelItem(int $id, int $item, Request $request, #[CurrentUser] User $actor, OrderRepository $orders, OrderItemWorkflow $workflow, ActionForms $forms, FormHandler $handler): Response
    {
        if ($orders->orderIdForItem($item) !== $id) {
            throw $this->createNotFoundException();
        }
        // No waiter-supplied usage decision; the service permits pending items only.
        return $this->perform($id, 'cancel_'.$item, $request, fn () => $workflow->cancelItem($actor, $item), $forms, $handler);
    }

    #[Route('/commandes/{id}/menus/{menu}/annuler', name: 'order_menu_cancel', requirements: ['id' => '\d+', 'menu' => '\d+'], methods: ['POST'])]
    public function cancelMenu(int $id, int $menu, Request $request, #[CurrentUser] User $actor, OrderRepository $orders, OrderItemWorkflow $workflow, ActionForms $forms, FormHandler $handler): Response
    {
        if ($orders->orderIdForMenu($menu) !== $id) {
            throw $this->createNotFoundException();
        }

        return $this->perform($id, 'cancel_menu_'.$menu, $request, fn () => $workflow->cancelMenu($actor, $menu), $forms, $handler);
    }

    #[Route('/commandes/{id}/cloturer', name: 'order_close', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function close(int $id, Request $request, #[CurrentUser] User $actor, OrderService $orders, ActionForms $forms, FormHandler $handler): Response
    {
        return $this->perform($id, 'order_close_'.$id, $request, fn () => $orders->close($actor, $id), $forms, $handler, 'bill_show');
    }

    #[Route('/commandes/{id}/liberer', name: 'order_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(int $id, Request $request, #[CurrentUser] User $actor, OrderService $orders, ActionForms $forms, FormHandler $handler): Response
    {
        return $this->perform($id, 'order_cancel_'.$id, $request, fn () => $orders->cancel($actor, $id), $forms, $handler, 'dining_room');
    }

    private function perform(int $id, string $name, Request $request, callable $operation, ActionForms $forms, FormHandler $handler, string $destination = 'order_show'): Response
    {
        $form = $forms->button($name);
        $result = $handler->handle($request, $form, $operation);
        if ($result->succeeded) {
            $this->addFlash('success', 'La commande a été mise à jour.');

            return $this->redirectToRoute($destination, $destination === 'dining_room' ? [] : ['id' => $id], 303);
        }

        return $this->render('order/action_error.html.twig', ['form' => $form, 'orderId' => $id], new Response(status: $result->status === 200 ? 422 : $result->status));
    }
}
