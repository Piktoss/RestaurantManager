<?php

declare(strict_types=1);

namespace App\Purchasing\Controller;

use App\Auth\Entity\User;
use App\Menu\Repository\CatalogViewRepository;
use App\Purchasing\Repository\PurchasingViewRepository;
use App\Purchasing\Service\PurchasingCatalogService;
use App\Shared\Form\ActionForms;
use App\Shared\Form\DecimalType;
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
final class PurchasingCatalogController extends AbstractController
{
    #[Route('/gestion/fournisseurs', name: 'supplier_list', methods: ['GET'])]
    public function suppliers(PurchasingViewRepository $purchases): Response
    {
        return $this->render('purchasing/suppliers.html.twig', ['suppliers' => $purchases->suppliers()]);
    }

    #[Route('/gestion/fournisseurs/nouveau', name: 'supplier_new', methods: ['GET', 'POST'])]
    #[Route('/gestion/fournisseurs/{id}', name: 'supplier_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function supplier(Request $request, #[CurrentUser] User $actor, PurchasingViewRepository $purchases, PurchasingCatalogService $catalog, ActionForms $forms, FormHandler $handler, ?int $id = null): Response
    {
        $supplier = $id === null ? ['is_active' => true] : $purchases->supplier($id);
        $form = $forms->builder('supplier', $supplier)
            ->add('name', Form\TextType::class, ['label' => 'Nom du fournisseur', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)]])
            ->add('email', Form\EmailType::class, ['label' => 'Adresse e-mail', 'required' => false, 'constraints' => [new Assert\Email(), new Assert\Length(max: 255)]])
            ->add('phone', Form\TelType::class, ['label' => 'Téléphone', 'required' => false, 'constraints' => [new Assert\Length(max: 255)]])
            ->add('address', Form\TextareaType::class, ['label' => 'Adresse', 'required' => false])
            ->add('is_active', Form\CheckboxType::class, ['label' => 'Fournisseur actif', 'required' => false])->getForm();
        $result = $handler->handle($request, $form, fn (array $d) => $catalog->saveSupplier($actor, $id, $d['name'], $d['email'], $d['phone'], $d['address'], $d['is_active']));
        if ($result->succeeded) {
            $this->addFlash('success', 'Le fournisseur a été enregistré.');

            return $this->redirectToRoute('supplier_list', [], 303);
        }

        return $this->render('menu/create.html.twig', ['title' => $id === null ? 'Nouveau fournisseur' : $supplier['name'], 'subtitle' => 'Les partenaires de votre maison.', 'form' => $form, 'back' => 'supplier_list'], new Response(status: $result->status));
    }

    #[Route('/gestion/produits', name: 'product_list', methods: ['GET'])]
    public function products(PurchasingViewRepository $purchases): Response
    {
        return $this->render('purchasing/products.html.twig', ['products' => $purchases->products()]);
    }

    #[Route('/gestion/produits/nouveau', name: 'product_new', methods: ['GET', 'POST'])]
    #[Route('/gestion/produits/{id}', name: 'product_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function product(Request $request, #[CurrentUser] User $actor, PurchasingViewRepository $purchases, CatalogViewRepository $ingredients, PurchasingCatalogService $catalog, ActionForms $forms, FormHandler $handler, ?int $id = null): Response
    {
        $product = $id === null ? [] : $purchases->product($id);
        $form = $forms->builder('product', $product)
            ->add('name', Form\TextType::class, ['label' => 'Nom du produit', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)]])
            ->add('ingredient_id', Form\ChoiceType::class, ['label' => 'Ingrédient brut', 'choices' => $ingredients->ingredientChoices('RAW'), 'placeholder' => 'Choisir un ingrédient'])
            ->add('package_quantity', DecimalType::class, ['label' => 'Quantité par colis · unité de base de l’ingrédient'])
            ->add('brand', Form\TextType::class, ['label' => 'Marque', 'required' => false, 'constraints' => [new Assert\Length(max: 255)]])
            ->add('barcode', Form\TextType::class, ['label' => 'Code-barres', 'required' => false, 'constraints' => [new Assert\Length(max: 255)]])->getForm();
        $result = $handler->handle($request, $form, fn (array $d) => $catalog->saveProduct($actor, $id, $d['ingredient_id'], $d['name'], $d['package_quantity'], $ingredients->ingredient($d['ingredient_id'])['unit'], $d['brand'], $d['barcode']));
        if ($result->succeeded) {
            $this->addFlash('success', 'Le produit a été enregistré. Les informations allergènes existantes ont été conservées.');

            return $this->redirectToRoute('product_list', [], 303);
        }

        return $this->render('menu/create.html.twig', ['title' => $id === null ? 'Nouveau produit' : $product['name'], 'subtitle' => 'Un conditionnement lié à un ingrédient brut. Les allergènes non renseignés restent inconnus.', 'form' => $form, 'back' => 'product_list'], new Response(status: $result->status));
    }
}
