<?php

declare(strict_types=1);

namespace App\Stock\Controller;

use App\Auth\Entity\User;
use App\Menu\Repository\CatalogViewRepository;
use App\Shared\Form\ActionForms;
use App\Shared\Form\DecimalType;
use App\Shared\Http\FormHandler;
use App\Stock\Repository\StockViewRepository;
use App\Stock\Service\InventoryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

#[IsGranted('ROLE_MANAGER')]
final class InventoryController extends AbstractController
{
    #[Route('/gestion/inventaires', name: 'inventory_list', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $actor, StockViewRepository $stock, CatalogViewRepository $catalog, InventoryService $inventory, ActionForms $forms, FormHandler $handler): Response
    {
        $form = $forms->builder('inventory')->add('ingredients', ChoiceType::class, ['label' => 'Ingrédients à compter', 'choices' => $catalog->ingredientChoices(), 'multiple' => true, 'expanded' => true, 'constraints' => [new Assert\Count(min: 1, minMessage: 'Sélectionnez au moins un ingrédient.')]])->getForm();
        $result = $handler->handle($request, $form, fn (array $d) => $inventory->create($actor, $d['ingredients']));
        if ($result->succeeded) {
            $this->addFlash('success', 'Le comptage a été ouvert. Aucun ajustement de stock n’a encore été effectué.');

            return $this->redirectToRoute('inventory_detail', ['id' => $result->value->getId()], 303);
        }

        return $this->render('stock/inventories.html.twig', ['inventories' => $stock->inventories(), 'form' => $form], new Response(status: $result->status));
    }

    #[Route('/gestion/inventaires/{id}', name: 'inventory_detail', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function detail(int $id, Request $request, #[CurrentUser] User $actor, StockViewRepository $stock, InventoryService $service, ActionForms $forms, FormHandler $handler): Response
    {
        $inventory = $stock->inventory($id);
        $lines = $stock->inventoryLines($id);
        $counts = $buttons = $operations = [];
        if ($inventory['status'] === 'DRAFT') {
            foreach ($lines as $line) {
                $ingredient = (int) $line['ingredient_id'];
                $counts[$ingredient] = $forms->builder('count_'.$ingredient, ['quantity' => $line['counted_quantity']])
                    ->add('quantity', DecimalType::class, ['label' => 'Compté · '.$line['unit'], 'positive' => false])->getForm();
                $operations[] = [$counts[$ingredient], fn (array $d) => $service->count($actor, $id, $ingredient, $d['quantity'])];
            }
            foreach (['refresh', 'validate'] as $action) {
                $buttons[$action] = $forms->button('inventory_'.$action.'_'.$id);
                $operations[] = [$buttons[$action], fn () => $service->{$action}($actor, $id)];
            }
        }
        $status = $request->isMethod('POST') ? 409 : 200;
        foreach ($operations as [$form, $operation]) {
            $result = $handler->handle($request, $form, $operation);
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'L’inventaire a été mis à jour.');

                return $this->redirectToRoute('inventory_detail', ['id' => $id], 303);
            }
        }

        return $this->render('stock/inventory_detail.html.twig', ['inventory' => $inventory, 'lines' => $lines, 'counts' => $counts, 'buttons' => $buttons, 'differences' => $service->preview($actor, $id)], new Response(status: $status));
    }
}
