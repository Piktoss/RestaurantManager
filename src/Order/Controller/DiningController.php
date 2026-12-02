<?php

declare(strict_types=1);

namespace App\Order\Controller;

use App\Auth\Entity\User;
use App\Order\Repository\OperationsViewRepository;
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
final class DiningController extends AbstractController
{
    #[Route('/salle', name: 'dining_room', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $actor, OperationsViewRepository $operations, OrderService $orders, ActionForms $forms, FormHandler $handler): Response
    {
        $tables = $operations->tables();
        $openForms = [];
        $status = 200;
        foreach ($tables as $table) {
            if (!$table['is_active'] || $table['order_id'] !== null) {
                continue;
            }
            $id = (int) $table['id'];
            $form = $forms->button('open_table_'.$id);
            $openForms[$id] = $form;
            $result = $handler->handle($request, $form, fn () => $orders->open($actor, $id));
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'La table est ouverte. Ajoutez les plats pour les envoyer en cuisine.');

                return $this->redirectToRoute('order_show', ['id' => $result->value->orderId], 303);
            }
        }

        return $this->render('order/dining.html.twig', ['tables' => $tables, 'openForms' => $openForms], new Response(status: $status));
    }

    #[Route('/commandes', name: 'order_list', methods: ['GET'])]
    public function orders(Request $request, OperationsViewRepository $operations): Response
    {
        return $this->render('order/list.html.twig', ['listing' => $operations->orders('OPEN', $request->query->getInt('page', 1)), 'closed' => false]);
    }
}
