<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Auth\Exception\IdentityConflict;
use App\Auth\Exception\InvitationDeliveryFailed;
use App\Auth\Exception\InvalidInvitation;
use App\Purchasing\Exception\AlreadyReceived;
use App\Shared\Exception\RetryableConflict;
use App\Stock\Exception\InsufficientStock;

final class UiErrorMapper
{
    public function message(\Throwable $error): string
    {
        if ($error instanceof InsufficientStock) {
            return 'Stock insuffisant. Une autre opération a pu réserver ces ingrédients. Actualisez et ajustez la quantité.';
        }
        if ($error instanceof RetryableConflict) {
            return 'Le stock est en cours de modification. Actualisez les données, puis réessayez.';
        }
        if ($error instanceof AlreadyReceived) {
            return 'Cet achat a déjà été réceptionné. Le stock n’a pas été modifié une seconde fois.';
        }
        if ($error instanceof InvalidInvitation) {
            return 'Cette invitation est invalide ou n’est plus disponible. Actualisez la liste des invitations.';
        }
        if ($error instanceof InvitationDeliveryFailed) {
            return 'L’invitation a été enregistrée, mais l’e-mail n’a pas pu être envoyé. Vérifiez la messagerie, puis renvoyez ou révoquez l’invitation.';
        }
        if ($error instanceof IdentityConflict) {
            return $error->getMessage(); // Controlled French identity service messages.
        }

        return match ($error->getMessage()) {
            'An active table without an open order is required.' => 'Cette table est inactive ou possède déjà une commande. Revenez à la salle pour la reprendre.',
            'A closed or cancelled order is immutable.' => 'Cette commande est déjà clôturée ou annulée. Revenez à la salle.',
            'Every item must be served or cancelled before closure.' => 'Servez ou annulez chaque article avant de clôturer l’addition.',
            'An empty or all-cancelled order must be cancelled, not billed.' => 'Cette commande ne contient aucun article facturable. Utilisez « Libérer la table ».',
            'Cancel all outstanding items or menus before cancelling the order.' => 'Annulez d’abord les articles ou menus encore en cours.',
            'Invalid kitchen transition or terminal item.' => 'Le statut de cet article a changé. Actualisez avant de réessayer.',
            'A composed menu must be cancelled as an entire group.' => 'Annulez le menu entier, depuis la commande.',
            'A menu with a served child must be fulfilled; partial refunds are unsupported.' => 'Un élément de ce menu a déjà été servi. Les autres doivent être servis ; l’annulation partielle est indisponible.',
            'A trusted kitchen decision about used inputs is required.' => 'Demandez au chef ou au responsable de préciser si les ingrédients ont été utilisés.',
            'An active dish with recipe instructions is required.', 'An active menu is required.' => 'Ce plat ou menu n’est plus actif. Actualisez la carte et choisissez un autre article.',
            'Resolve unknown stock valuation before confirming an order.', 'A component has unknown stock valuation.', 'A known current food valuation is required before formula pricing.', 'Unknown stock valuation requires manager resolution.' => 'La valorisation d’un ingrédient est inconnue. Le responsable doit enregistrer son achat ou sa production avant de poursuivre.',
            'The incoming per-unit valuation cannot be represented at eight decimals.', 'The weighted per-unit valuation cannot be represented at eight decimals.', 'The batch cost cannot be represented at eight decimals.' => 'La valorisation est trop faible pour la précision autorisée. Vérifiez les prix et les quantités avec le responsable avant de recommencer.',
            'Reserved stock does not reconcile with outstanding item ownership.', 'Reservation ownership does not reconcile with outstanding requirements.' => 'Les réservations ne correspondent plus aux commandes en cours. Demandez au responsable de vérifier les commandes et les stocks avant de poursuivre.',
            'An active menu needs a starter, a main course and a dessert option.' => 'Un menu actif doit proposer au moins une entrée, un plat et un dessert.',
            'Select three distinct dishes for a menu.', 'Select exactly one dish per menu category.', 'A selected dish is not an option in this menu.' => 'Sélectionnez exactement une entrée, un plat et un dessert parmi les choix du menu.',
            'Inactive ingredients cannot be added to a recipe.' => 'Un ingrédient sélectionné est inactif. Réactivez-le ou choisissez un autre ingrédient.',
            'An active dish requires instructions and direct ingredient quantities.', 'A dish without direct ingredients cannot be ordered.' => 'Ajoutez des instructions et au moins un ingrédient avant d’activer ce plat.',
            'Remove the dish from menus before changing its category.' => 'Retirez ce plat des menus avant de changer sa catégorie.',
            'Prepared ingredients require direct components.', 'Production instructions are required.' => 'Renseignez les instructions, le rendement et au moins un composant.',
            'A recipe cannot contain itself.', 'Ingredient recipes cannot contain cycles.', 'Ingredient recipes cannot contain a cycle.' => 'Cette recette crée un cycle entre préparations. Retirez le composant concerné.',
            'Production requires an active prepared ingredient with instructions.' => 'Sélectionnez une préparation active possédant une recette complète.',
            'Every included ingredient must be counted, including explicit zero.' => 'Comptez tous les ingrédients. Saisissez 0 pour un stock nul ; un champ vide reste non compté.',
            'Intervening or same-second movement: refresh the snapshot and recount.' => 'Un mouvement a eu lieu depuis le début du comptage. Actualisez l’instantané et recomptez les ingrédients.',
            'Resolve outstanding reservations before accepting a lower physical count.' => 'Le comptage est inférieur aux réservations. Résolvez les commandes concernées avant de valider.',
            'This inventory is already validated and immutable.' => 'Cet inventaire est déjà validé et ne peut plus être modifié.',
            'Create a new product instead of remapping a historically used product.' => 'Ce produit a déjà été acheté. Créez un nouveau produit pour changer d’ingrédient.',
            'An active supplier is required.' => 'Sélectionnez un fournisseur actif.',
            'Purchased products require an active raw ingredient.', 'Purchases require active raw ingredients.', 'A receipt requires active raw ingredients.' => 'Cet achat nécessite des ingrédients bruts actifs. Vérifiez les produits et leur activation.',
            'Invalid purchase status transition.', 'This purchase is already terminal.' => 'Le statut de cet achat a changé. Actualisez sa fiche avant de réessayer.',
            'Manual selling prices cannot be overwritten by automatic pricing.' => 'Ce plat utilise un prix manuel. Passez en mode automatique avant d’approuver la suggestion.',
            'Target food margin must be below 100 percent.' => 'La marge cible doit être comprise entre 0 et 100 % exclus.',
            'A category pricing rule is required.' => 'Renseignez d’abord la marge cible de cette catégorie.',
            default => $error instanceof \OverflowException
                ? 'La valeur est trop élevée. Réduisez le montant ou la quantité.'
                : ($error instanceof \InvalidArgumentException
                    ? 'Vérifiez les quantités, unités et montants saisis. Utilisez des nombres décimaux valides.'
                    : 'Cette opération est incompatible avec les données actuelles. Vérifiez la recette, les réservations et le statut, puis actualisez avant de réessayer.'),
        };
    }
}
