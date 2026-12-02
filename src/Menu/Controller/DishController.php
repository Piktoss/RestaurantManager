<?php

declare(strict_types=1);

namespace App\Menu\Controller;

use App\Auth\Entity\User;
use App\Menu\Enum\PricingMode;
use App\Menu\Form\DishType;
use App\Menu\Repository\CatalogViewRepository;
use App\Menu\Service\PricingView;
use App\Menu\Service\RecipeService;
use App\Shared\Form\RecipeCollectionType;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type as Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;

final class DishController extends AbstractController
{
    #[Route('/carte', name: 'dish_list', methods: ['GET'])]
    public function index(Request $request, CatalogViewRepository $catalog, PricingView $pricing): Response
    {
        $manager = $this->isGranted('ROLE_MANAGER');
        $listing = $catalog->dishes($request->query->getString('q'), $request->query->getString('category'), $request->query->getInt('page', 1), $manager);

        return $this->render('menu/dishes.html.twig', ['listing' => $listing, 'pricing' => $manager ? $pricing->forDishes($listing->rows) : []]);
    }

    #[Route('/carte/{id}', name: 'dish_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id, CatalogViewRepository $catalog): Response
    {
        return $this->render('menu/dish_detail.html.twig', ['dish' => $catalog->dish($id), 'lines' => $catalog->dishRecipe($id)]);
    }

    #[Route('/gestion/plats/nouveau', name: 'dish_new', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_MANAGER')]
    public function create(Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, RecipeService $recipes, FormHandler $handler): Response
    {
        $form = $this->createForm(DishType::class, ['ingredients' => [[]], 'mode' => 'MANUAL'], ['ingredient_choices' => $catalog->ingredientChoices()]);
        $result = $handler->handle($request, $form, fn (array $data) => $recipes->createDish($actor, $data['name'], $data['category'], $data['price'], PricingMode::from($data['mode']), $data['recipe'], RecipeCollectionType::quantities($data['ingredients']), $data['active']));
        if ($result->succeeded) {
            $this->addFlash('success', 'Le plat a été créé. Son prix est approuvé ; sa disponibilité suit les stocks.');

            return $this->redirectToRoute('dish_edit', ['id' => $result->value->getId()], 303);
        }

        return $this->render('menu/create.html.twig', ['title' => 'Nouveau plat', 'subtitle' => 'Une recette précise, un service serein.', 'form' => $form, 'back' => 'dish_list'], new Response(status: $result->status));
    }

    #[Route('/gestion/plats/{id}', name: 'dish_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_MANAGER')]
    public function edit(int $id, Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, RecipeService $recipes, FormHandler $handler): Response
    {
        $dish = $catalog->dish($id);
        $metadata = $this->container->get('form.factory')->createNamedBuilder('metadata', Form\FormType::class, $dish, ['csrf_token_id' => 'dish_metadata_'.$id])
            ->add('name', Form\TextType::class, ['label' => 'Nom', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)]])
            ->add('category', Form\ChoiceType::class, ['label' => 'Catégorie', 'choices' => DishType::CATEGORIES])
            ->add('description', Form\TextareaType::class, ['label' => 'Description', 'required' => false])->getForm();
        $recipe = $this->container->get('form.factory')->createNamedBuilder('recipe', Form\FormType::class, [
            'instructions' => $dish['recipe'],
            'ingredients' => array_map(static fn (array $line): array => ['ingredientId' => (int) $line['ingredient_id'], 'quantity' => $line['quantity']], $catalog->dishRecipe($id)),
        ], ['csrf_token_id' => 'dish_recipe_'.$id])
            ->add('instructions', Form\TextareaType::class, ['label' => 'Instructions', 'constraints' => [new Assert\NotBlank()], 'attr' => ['rows' => 5]])
            ->add('ingredients', RecipeCollectionType::class, ['entry_options' => ['choices' => $catalog->ingredientChoices()]])->getForm();
        $activation = $this->container->get('form.factory')->createNamedBuilder('activation', Form\FormType::class, ['active' => $dish['is_active']], ['csrf_token_id' => 'dish_active_'.$id])
            ->add('active', Form\CheckboxType::class, ['label' => 'Plat actif sur la carte', 'required' => false])->getForm();
        $status = 200;
        foreach ([[$metadata, fn (array $d) => $recipes->updateDish($actor, $id, $d['name'], $d['category'], $d['description'], $dish['image'])], [$recipe, fn (array $d) => $recipes->setDishRecipe($actor, $id, $d['instructions'], RecipeCollectionType::quantities($d['ingredients']))], [$activation, fn (array $d) => $recipes->setDishActive($actor, $id, $d['active'])]] as [$form, $operation]) {
            $result = $handler->handle($request, $form, $operation);
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'Le plat a été mis à jour.');

                return $this->redirectToRoute('dish_edit', ['id' => $id], 303);
            }
        }

        return $this->render('menu/dish_edit.html.twig', ['dish' => $dish, 'metadata' => $metadata, 'recipeForm' => $recipe, 'activation' => $activation], new Response(status: $status));
    }
}
