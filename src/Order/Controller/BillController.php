<?php

declare(strict_types=1);

namespace App\Order\Controller;

use App\Auth\Entity\User;
use App\Order\Repository\OperationsViewRepository;
use App\Order\Service\BillCalculator;
use App\Order\Service\OrderView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_MANAGER') or is_granted('ROLE_WAITER')"))]
final class BillController extends AbstractController
{
    #[Route('/factures', name: 'bill_list', methods: ['GET'])]
    public function index(Request $request, OperationsViewRepository $orders): Response
    {
        return $this->render('order/list.html.twig', ['listing' => $orders->orders('CLOSED', $request->query->getInt('page', 1)), 'closed' => true]);
    }

    #[Route('/factures/{id}', name: 'bill_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] User $actor, OrderView $orders, BillCalculator $bills): Response
    {
        $view = $orders->read($id);
        $closed = $view['order']['status'] === 'CLOSED';
        $bill = $closed ? $bills->customer($actor, $id) : null;
        $financial = $closed && $this->isGranted('ROLE_MANAGER') ? $bills->financial($actor, $id) : null;

        return $this->render('order/bill.html.twig', $view + ['bill' => $bill, 'financial' => $financial, 'closed' => $closed]);
    }
}
