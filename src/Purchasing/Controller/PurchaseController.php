<?php

declare(strict_types=1);

namespace App\Purchasing\Controller;

use App\Auth\Entity\User;
use App\Purchasing\Form\PurchaseType;
use App\Purchasing\Repository\PurchasingViewRepository;
use App\Purchasing\Service\PurchaseService;
use App\Shared\Form\ActionForms;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MANAGER')]
final class PurchaseController extends AbstractController
{
    #[Route('/gestion/achats', name: 'purchase_list', methods: ['GET'])]
    public function index(Request $request, PurchasingViewRepository $purchases): Response
    {
        return $this->render('purchasing/purchases.html.twig', ['listing' => $purchases->purchases($request->query->getInt('page', 1))]);
    }

    #[Route('/gestion/achats/nouveau', name: 'purchase_new', methods: ['GET', 'POST'])]
    public function create(Request $request, #[CurrentUser] User $actor, PurchasingViewRepository $purchases, PurchaseService $service, FormHandler $handler): Response
    {
        $suppliers = [];
        foreach ($purchases->suppliers() as $supplier) {
            if ($supplier['is_active']) {
                $suppliers[$supplier['name'].' (#'.$supplier['id'].')'] = (int) $supplier['id'];
            }
        }
        $form = $this->createForm(PurchaseType::class, ['lines' => [[]]], ['suppliers' => $suppliers, 'products' => $this->productChoices($purchases)]);
        $result = $handler->handle($request, $form, fn (array $d) => $service->create($actor, $d['supplier'], array_values($d['lines'])));
        if ($result->succeeded) {
            $this->addFlash('success', 'Le brouillon d’achat a été créé. Vérifiez-le avant de le commander.');

            return $this->redirectToRoute('purchase_detail', ['id' => $result->value->getId()], 303);
        }

        return $this->render('menu/create.html.twig', ['title' => 'Nouvel achat', 'subtitle' => 'Le stock sera alimenté uniquement à la réception.', 'form' => $form, 'back' => 'purchase_list'], new Response(status: $result->status));
    }

    #[Route('/gestion/achats/{id}', name: 'purchase_detail', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function detail(int $id, Request $request, #[CurrentUser] User $actor, PurchasingViewRepository $purchases, PurchaseService $service, ActionForms $forms, FormHandler $handler): Response
    {
        $purchase = $purchases->purchase($id);
        $lines = $purchases->lines($id);
        $buttons = [];
        $operations = [];
        foreach (['order', 'receive', 'cancel'] as $action) {
            $buttons[$action] = $forms->button('purchase_'.$action.'_'.$id);
            $operations[] = [$buttons[$action], fn () => $service->{$action}($actor, $id)];
        }
        $edit = null;
        if ($purchase['status'] === 'DRAFT') {
            $edit = $this->createForm(PurchaseType::class, ['lines' => array_map(static fn (array $l): array => ['productId' => (int) $l['product_id'], 'quantity' => $l['quantity'], 'unitPrice' => $l['unit_price']], $lines)], ['include_supplier' => false, 'products' => $this->productChoices($purchases)]);
            $operations[] = [$edit, fn (array $d) => $service->replaceLines($actor, $id, array_values($d['lines']))];
        }
        $status = 200;
        foreach ($operations as [$form, $operation]) {
            $result = $handler->handle($request, $form, $operation);
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'L’achat a été mis à jour.');

                return $this->redirectToRoute('purchase_detail', ['id' => $id], 303);
            }
        }

        $purchase = $purchases->purchase($id);

        return $this->render('purchasing/purchase_detail.html.twig', ['purchase' => $purchase, 'lines' => $purchases->lines($id), 'total' => $service->total($actor, $id), 'buttons' => $buttons, 'editForm' => $purchase['status'] === 'DRAFT' ? $edit : null], new Response(status: $status));
    }

    private function productChoices(PurchasingViewRepository $purchases): array
    {
        $choices = [];
        foreach ($purchases->products() as $product) {
            $choices[$product['name'].' · '.$product['package_quantity'].' '.$product['unit'].' (#'.$product['id'].')'] = (int) $product['id'];
        }

        return $choices;
    }
}
