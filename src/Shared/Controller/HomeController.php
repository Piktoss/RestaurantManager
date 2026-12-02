<?php

declare(strict_types=1);

namespace App\Shared\Controller;

use App\Order\Repository\OperationsViewRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(): Response
    {
        return $this->redirectToRoute(match (true) {
            $this->isGranted('ROLE_MANAGER') => 'manager_home',
            $this->isGranted('ROLE_CHEF') => 'kitchen_board',
            default => 'dining_room',
        });
    }

    #[Route('/gestion', name: 'manager_home', methods: ['GET'])]
    #[IsGranted('ROLE_MANAGER')]
    public function manager(OperationsViewRepository $operations): Response
    {
        return $this->render('manager/home.html.twig', ['overview' => $operations->overview()]);
    }
}
