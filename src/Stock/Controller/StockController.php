<?php

declare(strict_types=1);

namespace App\Stock\Controller;

use App\Menu\Repository\CatalogViewRepository;
use App\Stock\Repository\StockViewRepository;
use App\Stock\Service\StockAvailabilityView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_MANAGER') or is_granted('ROLE_CHEF')"))]
final class StockController extends AbstractController
{
    #[Route('/stocks', name: 'stock_list', methods: ['GET'])]
    public function index(Request $request, CatalogViewRepository $catalog): Response
    {
        return $this->render('stock/index.html.twig', ['listing' => $catalog->ingredients($request->query->getString('q'), $request->query->getString('type'), $request->query->getBoolean('low'), $request->query->getInt('page', 1), $this->isGranted('ROLE_MANAGER'))]);
    }

    #[Route('/stocks/{id}', name: 'stock_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id, Request $request, CatalogViewRepository $catalog, StockViewRepository $stock): Response
    {
        $manager = $this->isGranted('ROLE_MANAGER');

        return $this->render('stock/detail.html.twig', ['ingredient' => $catalog->ingredient($id, $manager), 'components' => $catalog->components($id), 'listing' => $stock->movements($id, $manager, $request->query->getInt('page', 1))]);
    }

    #[Route('/stocks/{id}/disponibilite', name: 'stock_snapshot', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function snapshot(int $id, Request $request, StockAvailabilityView $view): JsonResponse
    {
        try {
            return $this->json($view->read($id, $request->query->getString('quantity'), $request->query->getString('unit')));
        } catch (\InvalidArgumentException|\OverflowException) {
            return $this->json(['message' => 'Vérifiez la quantité et choisissez une unité compatible avec cet ingrédient.'], 422);
        }
    }
}
