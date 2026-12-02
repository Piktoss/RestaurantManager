<?php

declare(strict_types=1);

namespace App\Stock\Controller;

use App\Auth\Entity\User;
use App\Menu\Repository\CatalogViewRepository;
use App\Shared\Form\ActionForms;
use App\Shared\Form\DecimalType;
use App\Shared\Http\FormHandler;
use App\Stock\Repository\StockViewRepository;
use App\Stock\Service\WasteService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

#[IsGranted(new Expression("is_granted('ROLE_MANAGER') or is_granted('ROLE_CHEF')"))]
final class WasteController extends AbstractController
{
    #[Route('/pertes', name: 'waste_index', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, StockViewRepository $stock, WasteService $waste, ActionForms $forms, FormHandler $handler): Response
    {
        $selectedId = $request->query->getInt('ingredient');
        $selected = $selectedId > 0 ? $catalog->ingredient($selectedId) : null;
        $form = $forms->builder('waste', $selected === null ? [] : ['ingredient' => $selectedId, 'unit' => $selected['unit']])
            ->add('ingredient', ChoiceType::class, ['label' => 'Ingrédient concerné', 'choices' => $catalog->ingredientChoices(), 'placeholder' => 'Choisir un ingrédient'])
            ->add('quantity', DecimalType::class, ['label' => 'Quantité perdue', 'scale' => 6])
            ->add('unit', ChoiceType::class, ['label' => 'Unité', 'choices' => ['g' => 'g', 'kg' => 'kg', 'ml' => 'ml', 'l' => 'l', 'Pièce(s)' => 'piece']])
            ->add('reason', TextareaType::class, ['label' => 'Motif de la perte', 'constraints' => [new Assert\NotBlank(message: 'Précisez le motif de la perte.'), new Assert\Length(max: 2000)]])->getForm();
        $result = $handler->handle($request, $form, fn (array $d) => $waste->declare($actor, $d['ingredient'], $d['quantity'], $d['unit'], $d['reason']));
        if ($result->succeeded) {
            $this->addFlash('success', 'La perte a été enregistrée sur le stock de cet ingrédient.');

            return $this->redirectToRoute('waste_index', [], 303);
        }

        return $this->render('stock/waste.html.twig', ['form' => $form, 'selected' => $selected, 'listing' => $stock->movements(null, $this->isGranted('ROLE_MANAGER'), $request->query->getInt('page', 1), 'WASTE')], new Response(status: $result->status));
    }
}
