<?php

declare(strict_types=1);

namespace App\Order\Controller;

use App\Auth\Entity\User;
use App\Order\Repository\OperationsViewRepository;
use App\Order\Repository\OrderRepository;
use App\Order\Service\OrderItemWorkflow;
use App\Shared\Form\ActionForms;
use App\Shared\Http\FormHandler;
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
final class KitchenCancellationController extends AbstractController
{
    #[Route('/cuisine/annuler/{kind}/{id}', name: 'kitchen_cancel', requirements: ['kind' => 'article|menu', 'id' => '\d+'], methods: ['GET', 'POST'])]
    public function cancel(string $kind, int $id, Request $request, #[CurrentUser] User $actor, OrderRepository $orders, OperationsViewRepository $operations, OrderItemWorkflow $workflow, ActionForms $forms, FormHandler $handler): Response
    {
        $orderId = $kind === 'menu' ? $orders->orderIdForMenu($id) : $orders->orderIdForItem($id);
        $items = $operations->cancellationItems($orderId, $kind, $id);
        if ($items === []) {
            throw $this->createNotFoundException();
        }
        $builder = $forms->builder('kitchen_cancel_'.$kind.'_'.$id);
        foreach ($items as $item) {
            if (in_array($item['status'], ['PREPARING', 'READY'], true)) {
                $builder->add('used_'.$item['id'], ChoiceType::class, ['label' => $item['name'].' · ingrédients utilisés ?', 'choices' => ['Non, libérer la réservation' => 'unused', 'Oui, enregistrer une perte' => 'used'], 'placeholder' => 'Décision de la cuisine', 'constraints' => [new Assert\NotBlank()]]);
            }
        }
        $form = $builder->add('reason', TextareaType::class, ['label' => 'Motif de l’annulation', 'constraints' => [new Assert\NotBlank(message: 'Précisez le motif.'), new Assert\Length(max: 2000)]])->getForm();
        $result = $handler->handle($request, $form, function (array $d) use ($actor, $id, $kind, $items, $workflow) {
            $decisions = [];
            foreach ($items as $item) {
                if (isset($d['used_'.$item['id']])) {
                    $decisions[(int) $item['id']] = $d['used_'.$item['id']] === 'used';
                }
            }

            return $kind === 'menu' ? $workflow->cancelMenu($actor, $id, $decisions, $d['reason']) : $workflow->cancelItem($actor, $id, $decisions[$id] ?? null, $d['reason']);
        });
        if ($result->succeeded) {
            $this->addFlash('success', 'L’annulation a été enregistrée avec la décision de la cuisine.');

            return $this->redirectToRoute('kitchen_board', [], 303);
        }

        return $this->render('order/kitchen_cancel.html.twig', ['items' => $items, 'form' => $form, 'kind' => $kind], new Response(status: $result->status));
    }
}
