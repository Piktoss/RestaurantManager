<?php

declare(strict_types=1);

namespace App\Stock\Controller;

use App\Auth\Entity\User;
use App\Menu\Repository\CatalogViewRepository;
use App\Shared\Form\ActionForms;
use App\Shared\Form\DecimalType;
use App\Shared\Http\FormHandler;
use App\Stock\Repository\StockViewRepository;
use App\Stock\Service\ProductionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_MANAGER') or is_granted('ROLE_CHEF')"))]
final class ProductionController extends AbstractController
{
    #[Route('/production', name: 'production_index', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, StockViewRepository $stock, ProductionService $production, ActionForms $forms, FormHandler $handler): Response
    {
        $form = $forms->builder('preview', [], ['csrf_protection' => false])->setMethod('GET')
            ->add('ingredient', ChoiceType::class, ['label' => 'Préparation', 'choices' => $catalog->ingredientChoices('PREPARED'), 'placeholder' => 'Choisir une préparation'])
            ->add('planned', DecimalType::class, ['label' => 'Quantité prévue · unité de base'])->getForm();
        // A read-only preview uses GET and does not need a CSRF token.
        $previewRequest = clone $request;
        $previewRequest->setMethod('GET');
        $previewResult = $handler->handle($previewRequest, $form, fn (array $d) => $production->preview($actor, $d['ingredient'], $d['planned']));
        $preview = $previewResult->value;
        $ingredient = $preview === null ? null : $catalog->ingredient($preview->ingredientId);
        $components = $preview === null ? [] : $catalog->components($preview->ingredientId);
        $confirm = null;
        $status = $request->isMethod('POST') && $preview === null ? 400 : $previewResult->status;
        if ($preview !== null) {
            $confirm = $forms->builder('confirm_batch')->add('actual', DecimalType::class, ['label' => 'Quantité réellement produite · '.$ingredient['unit']])->getForm();
            $result = $handler->handle($request, $confirm, fn (array $d) => $production->confirm($actor, $preview->ingredientId, $preview->plannedQuantity, $d['actual']));
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'La production terminée a été enregistrée. Les stocks ont été mis à jour.');

                return $this->redirectToRoute('production_index', [], 303);
            }
        }

        return $this->render('stock/production.html.twig', ['form' => $form, 'preview' => $preview, 'ingredient' => $ingredient, 'components' => $components, 'confirmForm' => $confirm, 'batches' => $stock->batches($this->isGranted('ROLE_MANAGER'))], new Response(status: $status));
    }
}
