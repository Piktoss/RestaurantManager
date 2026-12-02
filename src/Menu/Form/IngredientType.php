<?php

declare(strict_types=1);

namespace App\Menu\Form;

use App\Shared\Form\DecimalType;
use App\Shared\Form\RecipeCollectionType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class IngredientType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, ['label' => 'Nom de l’ingrédient', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)]])
            ->add('unit', ChoiceType::class, ['label' => 'Unité de base', 'choices' => ['Grammes · g' => 'g', 'Millilitres · ml' => 'ml', 'Pièces' => 'piece']]);
        if ($options['prepared']) {
            $builder->add('recipe', TextareaType::class, ['label' => 'Instructions', 'constraints' => [new Assert\NotBlank()], 'attr' => ['rows' => 4]])
                ->add('yield', DecimalType::class, ['label' => 'Rendement standard · unité de base'])
                ->add('components', RecipeCollectionType::class, ['label' => 'Composants directs', 'entry_options' => ['choices' => $options['ingredient_choices']]]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['prepared' => false, 'ingredient_choices' => [], 'csrf_token_id' => 'create_ingredient']);
    }
}
