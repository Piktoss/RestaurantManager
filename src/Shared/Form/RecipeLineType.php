<?php

declare(strict_types=1);

namespace App\Shared\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class RecipeLineType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('ingredientId', ChoiceType::class, ['label' => 'Ingrédient · unité de base', 'choices' => $options['choices'], 'placeholder' => 'Choisir un ingrédient', 'constraints' => [new Assert\NotBlank(message: 'Choisissez un ingrédient.')]])
            ->add('quantity', DecimalType::class, ['label' => 'Quantité en unité de base']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['choices' => []]);
    }
}
