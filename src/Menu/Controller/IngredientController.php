<?php

declare(strict_types=1);

namespace App\Menu\Controller;

use App\Auth\Entity\User;
use App\Menu\Enum\IngredientType as Kind;
use App\Menu\Form\IngredientType;
use App\Menu\Repository\CatalogViewRepository;
use App\Menu\Service\RecipeService;
use App\Shared\Enum\Unit;
use App\Shared\Form\DecimalType;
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

#[IsGranted('ROLE_MANAGER')]
final class IngredientController extends AbstractController
{
    #[Route('/gestion/ingredients', name: 'ingredient_list', methods: ['GET'])]
    public function index(Request $request, CatalogViewRepository $catalog): Response
    {
        return $this->render('menu/ingredients.html.twig', ['listing' => $catalog->ingredients($request->query->getString('q'), $request->query->getString('type'), false, $request->query->getInt('page', 1), true)]);
    }

    #[Route('/gestion/ingredients/nouveau/{kind}', name: 'ingredient_new', requirements: ['kind' => 'RAW|PREPARED'], defaults: ['kind' => 'RAW'], methods: ['GET', 'POST'])]
    public function create(string $kind, Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, RecipeService $recipes, FormHandler $handler): Response
    {
        $prepared = $kind === 'PREPARED';
        $form = $this->createForm(IngredientType::class, $prepared ? ['components' => [[]]] : null, ['prepared' => $prepared, 'ingredient_choices' => $catalog->ingredientChoices()]);
        $result = $handler->handle($request, $form, fn (array $d) => $recipes->createIngredient($actor, $d['name'], Kind::from($kind), Unit::from($d['unit']), $d['recipe'] ?? null, $d['yield'] ?? null, RecipeCollectionType::quantities($d['components'] ?? [])));
        if ($result->succeeded) {
            $this->addFlash('success', 'L’ingrédient a été créé. Le stock sera alimenté par les achats ou la production.');

            return $this->redirectToRoute('ingredient_edit', ['id' => $result->value->getId()], 303);
        }

        return $this->render('menu/create.html.twig', ['title' => $prepared ? 'Nouvelle préparation' : 'Nouvel ingrédient brut', 'subtitle' => 'Les unités de base restent fixes après création.', 'form' => $form, 'back' => 'ingredient_list'], new Response(status: $result->status));
    }

    #[Route('/gestion/ingredients/{id}', name: 'ingredient_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, RecipeService $recipes, FormHandler $handler): Response
    {
        $ingredient = $catalog->ingredient($id, true);
        $metadata = $this->container->get('form.factory')->createNamedBuilder('metadata', Form\FormType::class, ['name' => $ingredient['name'], 'minimum' => $ingredient['minimum_stock'], 'active' => $ingredient['is_active']], ['csrf_token_id' => 'ingredient_metadata_'.$id])
            ->add('name', Form\TextType::class, ['label' => 'Nom', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)]])
            ->add('minimum', DecimalType::class, ['label' => 'Seuil d’alerte · '.$ingredient['unit'], 'positive' => false])
            ->add('active', Form\CheckboxType::class, ['label' => 'Ingrédient actif', 'required' => false])->getForm();
        $result = $handler->handle($request, $metadata, fn (array $d) => $recipes->updateIngredient($actor, $id, $d['name'], $d['minimum'], $d['active']));
        $status = $result->status;
        if ($result->succeeded) {
            $this->addFlash('success', 'Les informations de l’ingrédient ont été enregistrées.');

            return $this->redirectToRoute('ingredient_edit', ['id' => $id], 303);
        }
        $recipe = null;
        if ($ingredient['type'] === 'PREPARED') {
            $recipe = $this->container->get('form.factory')->createNamedBuilder('recipe', Form\FormType::class, ['instructions' => $ingredient['recipe'], 'yield' => $ingredient['yield_quantity'], 'components' => array_map(static fn (array $l): array => ['ingredientId' => (int) $l['ingredient_id'], 'quantity' => $l['quantity']], $catalog->components($id))], ['csrf_token_id' => 'ingredient_recipe_'.$id])
                ->add('instructions', Form\TextareaType::class, ['label' => 'Instructions', 'constraints' => [new Assert\NotBlank()]])
                ->add('yield', DecimalType::class, ['label' => 'Rendement standard · '.$ingredient['unit']])
                ->add('components', RecipeCollectionType::class, ['entry_options' => ['choices' => $catalog->ingredientChoices()]])->getForm();
            $result = $handler->handle($request, $recipe, fn (array $d) => $recipes->setPreparedRecipe($actor, $id, $d['instructions'], $d['yield'], RecipeCollectionType::quantities($d['components'])));
            $status = max($status, $result->status);
            if ($result->succeeded) {
                $this->addFlash('success', 'La recette de préparation a été enregistrée.');

                return $this->redirectToRoute('ingredient_edit', ['id' => $id], 303);
            }
        }

        return $this->render('menu/ingredient_edit.html.twig', ['ingredient' => $ingredient, 'metadata' => $metadata, 'recipeForm' => $recipe], new Response(status: $status));
    }
}
