<?php

declare(strict_types=1);

namespace App\Purchasing\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class PurchaseType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['include_supplier']) {
            $builder->add('supplier', ChoiceType::class, ['label' => 'Fournisseur', 'choices' => $options['suppliers'], 'placeholder' => 'Choisir un fournisseur']);
        }
        $builder->add('lines', CollectionType::class, [
            'label' => 'Produits commandés', 'entry_type' => PurchaseLineType::class, 'entry_options' => ['products' => $options['products']], 'allow_add' => true, 'allow_delete' => true,
            'constraints' => [new Assert\Count(min: 1, max: 100, minMessage: 'Ajoutez au moins un produit.'), new Assert\Callback(static function (mixed $rows, ExecutionContextInterface $context): void {
                $ids = array_column($rows ?? [], 'productId');
                if (count($ids) !== count(array_unique($ids))) {
                    $context->buildViolation('Chaque produit doit apparaître une seule fois.')->addViolation();
                }
            })],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['suppliers' => [], 'products' => [], 'include_supplier' => true, 'csrf_token_id' => 'purchase_lines']);
    }
}
