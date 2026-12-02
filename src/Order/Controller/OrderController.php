<?php

declare(strict_types=1);

namespace App\Order\Controller;

use App\Auth\Entity\User;
use App\Menu\Form\DishType;
use App\Menu\Repository\CatalogViewRepository;
use App\Order\Form\OrderActionForms;
use App\Order\Service\OrderService;
use App\Order\Service\OrderView;
use App\Shared\Form\ActionForms;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\Extension\Core\Type as Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

#[IsGranted(new Expression("is_granted('ROLE_MANAGER') or is_granted('ROLE_WAITER')"))]
final class OrderController extends AbstractController
{
    #[Route('/commandes/{id}', name: 'order_show', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function show(int $id, Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, OrderView $orders, OrderService $service, OrderActionForms $actions, ActionForms $forms, FormHandler $handler): Response
    {
        $view = $orders->read($id);
        if ($view['order']['status'] === 'CLOSED') {
            return $this->redirectToRoute('bill_show', ['id' => $id]);
        }
        $listing = $catalog->dishes($request->query->getString('q'), $request->query->getString('category'), $request->query->getInt('page', 1));
        $menus = $catalog->menus();
        $dishForms = $menuForms = [];
        $operations = [];
        if (in_array($view['order']['status'], ['DRAFT', 'CONFIRMED'], true)) {
            foreach ($listing->rows as $dish) {
                $dishId = (int) $dish['id'];
                $dishForms[$dishId] = $forms->builder('add_dish_'.$dishId, ['quantity' => 1])
                    ->add('quantity', Form\IntegerType::class, ['label' => 'Quantité', 'constraints' => [new Assert\NotBlank(), new Assert\Range(min: 1, max: 1000)], 'attr' => ['min' => 1, 'max' => 1000]])
                    ->add('notes', Form\TextType::class, ['label' => 'Note pour la cuisine', 'required' => false, 'constraints' => [new Assert\Length(max: 2000)]])->getForm();
                $operations[] = [$dishForms[$dishId], fn (array $d) => $service->addDish($actor, $id, $dishId, $d['quantity'], $d['notes'])];
            }
            foreach ($menus as $menu) {
                if (!$menu['is_active']) {
                    continue;
                }
                $menuId = (int) $menu['id'];
                $builder = $forms->builder('add_menu_'.$menuId);
                foreach (DishType::CATEGORIES as $label => $category) {
                    $choices = [];
                    foreach ($menu['options'] as $option) {
                        if ($option['category'] === $category && $option['is_active'] && $option['is_available']) {
                            $choices[$option['name']] = (int) $option['id'];
                        }
                    }
                    $builder->add($category, Form\ChoiceType::class, ['label' => $label, 'choices' => $choices, 'placeholder' => $choices === [] ? 'Aucun choix disponible' : 'Choisir', 'constraints' => [new Assert\NotBlank(message: 'Choisissez un plat disponible dans chaque catégorie.')]]);
                }
                $menuForms[$menuId] = $builder->getForm();
                $operations[] = [$menuForms[$menuId], fn (array $d) => $service->addMenu($actor, $id, $menuId, [$d['STARTER'], $d['MAIN_COURSE'], $d['DESSERT']])];
            }
        }
        $status = 200;
        foreach ($operations as [$form, $operation]) {
            $result = $handler->handle($request, $form, $operation);
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'Article accepté et envoyé en cuisine. Les ingrédients sont réservés.');

                return $this->redirectToRoute('order_show', ['id' => $id] + $request->query->all(), 303);
            }
        }

        if ($request->isMethod('POST')) {
            // Refresh accepted state after conflicts while retaining bound, non-sensitive form input.
            $view = $orders->read($id);
            $listing = $catalog->dishes($request->query->getString('q'), $request->query->getString('category'), $request->query->getInt('page', 1));
            $menus = $catalog->menus();
        }

        return $this->render('order/show.html.twig', $view + ['listing' => $listing, 'catalogMenus' => $menus, 'dishForms' => $dishForms, 'menuForms' => $menuForms, 'actions' => $actions->forOrder($view), 'version' => hash('sha256', serialize($view))], new Response(status: $status));
    }

    #[Route('/commandes/{id}/fragment', name: 'order_fragment', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function fragment(int $id, OrderView $orders, OrderActionForms $actions): Response
    {
        $view = $orders->read($id);

        return $this->render('order/_summary.html.twig', $view + ['actions' => $actions->forOrder($view), 'version' => hash('sha256', serialize($view))], new Response(headers: ['X-Maison-Fragment' => 'order']));
    }
}
