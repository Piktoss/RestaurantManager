<?php

declare(strict_types=1);

namespace App\Menu\Controller;

use App\Auth\Entity\User;
use App\Menu\Form\MenuType;
use App\Menu\Repository\CatalogViewRepository;
use App\Menu\Service\MenuService;
use App\Shared\Http\FormHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class MenuController extends AbstractController
{
    #[Route('/menus', name: 'menu_list', methods: ['GET'])]
    public function index(CatalogViewRepository $catalog): Response
    {
        return $this->render('menu/menus.html.twig', ['menus' => $catalog->menus()]);
    }

    #[Route('/gestion/menus/nouveau', name: 'menu_new', methods: ['GET', 'POST'])]
    #[Route('/gestion/menus/{id}', name: 'menu_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_MANAGER')]
    public function edit(Request $request, #[CurrentUser] User $actor, CatalogViewRepository $catalog, MenuService $menus, FormHandler $handler, ?int $id = null): Response
    {
        $menu = $id === null ? null : $catalog->menu($id);
        $form = $this->createForm(MenuType::class, $menu === null ? ['dishes' => []] : ['name' => $menu['name'], 'description' => $menu['description'], 'price' => $menu['selling_price'], 'active' => $menu['is_active'], 'dishes' => array_map('intval', array_column($menu['options'], 'id'))], ['dishes' => $catalog->dishChoices()]);
        $result = $handler->handle($request, $form, fn (array $d) => $id === null
            ? $menus->create($actor, $d['name'], $d['price'], $d['dishes'], $d['active'], $d['description'])
            : $menus->update($actor, $id, $d['name'], $d['price'], $d['dishes'], $d['active'], $d['description']));
        if ($result->succeeded) {
            $this->addFlash('success', 'Le menu a été enregistré.');

            return $this->redirectToRoute('menu_list', [], 303);
        }

        return $this->render('menu/create.html.twig', ['title' => $menu === null ? 'Nouveau menu' : $menu['name'], 'subtitle' => 'Une entrée, un plat, un dessert. Un prix fixe.', 'form' => $form, 'back' => 'menu_list'], new Response(status: $result->status));
    }
}
