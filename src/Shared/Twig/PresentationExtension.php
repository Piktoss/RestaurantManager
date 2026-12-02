<?php

declare(strict_types=1);

namespace App\Shared\Twig;

use App\Shared\Service\Decimal;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class PresentationExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('mad', $this->money(...)), new TwigFilter('quantity', $this->quantity(...)), new TwigFilter('label_fr', $this->label(...)), new TwigFilter('form_view', $this->formView(...)), new TwigFilter('error_summary', $this->errorSummary(...))];
    }

    public function formView(FormInterface|FormView $form): FormView
    {
        return $form instanceof FormInterface ? $form->createView() : $form;
    }

    public function errorSummary(FormView $form): array
    {
        $errors = [];
        foreach ($form->vars['errors'] ?? [] as $error) {
            $errors[] = ['id' => $form->vars['id'], 'message' => $error->getMessage()];
        }
        foreach ($form->children as $child) {
            array_push($errors, ...$this->errorSummary($child));
        }

        return $errors;
    }

    public function money(?string $value): string
    {
        return $value === null ? 'Inconnu' : $this->format(Decimal::round($value, 2)).' MAD';
    }

    public function quantity(?string $value): string
    {
        return $value === null ? 'Non compté' : $this->format(Decimal::validate($value));
    }

    private function format(string $value): string
    {
        $parts = explode('.', $value, 2);
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', "\u{202F}", $parts[0]);

        return $integer.(isset($parts[1]) ? ','.$parts[1] : '');
    }

    public function label(string $value): string
    {
        return match ($value) {
            'MANAGER' => 'Responsable', 'CHEF' => 'Chef de cuisine', 'WAITER' => 'Serveur',
            'STARTER' => 'Entrées', 'MAIN_COURSE' => 'Plats', 'DESSERT' => 'Desserts',
            'RAW' => 'Brut', 'PREPARED' => 'Préparation', 'AUTOMATIC' => 'Automatique', 'MANUAL' => 'Manuel',
            'PENDING' => 'En attente', 'PREPARING' => 'En préparation', 'READY' => 'Prêt à servir', 'SERVED' => 'Servi',
            'DRAFT' => 'Brouillon', 'CONFIRMED' => 'En cours', 'CLOSED' => 'Clôturée', 'CANCELLED' => 'Annulé',
            'ORDERED' => 'Commandé', 'RECEIVED' => 'Réceptionné', 'VALIDATED' => 'Validé',
            'PURCHASE' => 'Réception d’achat', 'PRODUCTION_INPUT' => 'Composant consommé', 'PRODUCTION_OUTPUT' => 'Production',
            'SERVING' => 'Service', 'WASTE' => 'Perte', 'INVENTORY_ADJUSTMENT' => 'Ajustement d’inventaire',
            'UNKNOWN' => 'Allergènes inconnus', 'KNOWN' => 'Allergènes renseignés', 'piece' => 'pièce(s)',
            default => $value,
        };
    }
}
