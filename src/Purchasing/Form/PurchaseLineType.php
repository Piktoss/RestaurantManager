<?php

declare(strict_types=1);

namespace App\Purchasing\Form;

use App\Shared\Form\DecimalType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PurchaseLineType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('productId', ChoiceType::class, ['label' => 'Produit · conditionnement', 'choices' => $options['products'], 'placeholder' => 'Choisir un produit'])
            ->add('quantity', DecimalType::class, ['label' => 'Nombre de colis'])
            ->add('unitPrice', DecimalType::class, ['label' => 'Prix par colis · MAD', 'positive' => false, 'scale' => 2]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['products' => []]);
    }
}
