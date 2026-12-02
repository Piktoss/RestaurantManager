<?php

declare(strict_types=1);

namespace App\Menu\Controller;

use App\Auth\Entity\User;
use App\Menu\Enum\PricingMode;
use App\Menu\Form\DishType;
use App\Menu\Repository\CatalogViewRepository;
use App\Menu\Service\PricingService;
use App\Menu\Service\PricingView;
use App\Menu\Service\RecipeService;
use App\Shared\Form\ActionForms;
use App\Shared\Form\DecimalType;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MANAGER')]
final class PricingController extends AbstractController
{
    #[Route('/gestion/tarification', name: 'pricing_list', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, PricingView $view, PricingService $pricing, RecipeService $recipes, ActionForms $forms, FormHandler $handler): Response
    {
        $listing = $catalog->dishes($request->query->getString('q'), $request->query->getString('category'), $request->query->getInt('page', 1), true);
        $rules = $catalog->pricingRules();
        $ruleForms = $dishForms = [];
        $operations = [];
        foreach (DishType::CATEGORIES as $category) {
            $ruleForms[$category] = $forms->builder('rule_'.$category, ['margin' => $rules[$category] ?? null])
                ->add('margin', DecimalType::class, ['label' => 'Marge cible · %', 'positive' => false, 'scale' => 4])->getForm();
            $operations[] = [$ruleForms[$category], fn (array $d) => $recipes->setPricingRule($actor, $category, $d['margin'])];
        }
        foreach ($listing->rows as $dish) {
            $id = (int) $dish['id'];
            $dishForms[$id]['manual'] = $forms->builder('manual_'.$id, ['price' => $dish['selling_price']])
                ->add('price', DecimalType::class, ['label' => 'Prix manuel · MAD', 'positive' => false, 'scale' => 2])->getForm();
            $dishForms[$id]['mode'] = $forms->builder('mode_'.$id, ['mode' => $dish['pricing_mode']])
                ->add('mode', ChoiceType::class, ['label' => 'Mode', 'choices' => ['Manuel' => 'MANUAL', 'Automatique' => 'AUTOMATIC']])->getForm();
            $dishForms[$id]['apply'] = $forms->button('apply_'.$id);
            $operations[] = [$dishForms[$id]['manual'], fn (array $d) => $pricing->setManualPrice($actor, $id, $d['price'])];
            $operations[] = [$dishForms[$id]['mode'], fn (array $d) => $pricing->setMode($actor, $id, PricingMode::from($d['mode']))];
            $operations[] = [$dishForms[$id]['apply'], fn () => $pricing->applyAutomatic($actor, $id)];
        }
        $status = 200;
        foreach ($operations as [$form, $operation]) {
            $result = $handler->handle($request, $form, $operation);
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'La tarification a été enregistrée. Les commandes existantes conservent leurs prix.');

                return $this->redirectToRoute('pricing_list', $request->query->all(), 303);
            }
        }

        return $this->render('menu/pricing.html.twig', ['listing' => $listing, 'pricing' => $view->forDishes($listing->rows), 'ruleForms' => $ruleForms, 'dishForms' => $dishForms], new Response(status: $status));
    }
}
