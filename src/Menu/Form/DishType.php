<?php

declare(strict_types=1);

namespace App\Menu\Form;

use App\Shared\Form\DecimalType;
use App\Shared\Form\RecipeCollectionType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class DishType extends AbstractType
{
    public const CATEGORIES = ['Entrées' => 'STARTER', 'Plats' => 'MAIN_COURSE', 'Desserts' => 'DESSERT'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, ['label' => 'Nom du plat', 'constraints' => [new Assert\NotBlank(message: 'Renseignez le nom du plat.'), new Assert\Length(max: 255)]])
            ->add('category', ChoiceType::class, ['label' => 'Catégorie', 'choices' => self::CATEGORIES])
            ->add('price', DecimalType::class, ['label' => 'Prix approuvé · MAD', 'positive' => false, 'scale' => 2])
            ->add('mode', ChoiceType::class, ['label' => 'Mode de tarification', 'choices' => ['Manuel' => 'MANUAL', 'Automatique, sur approbation' => 'AUTOMATIC']])
            ->add('recipe', TextareaType::class, ['label' => 'Instructions de préparation', 'attr' => ['rows' => 4], 'constraints' => [new Assert\NotBlank(message: 'Renseignez les instructions.')]])
            ->add('ingredients', RecipeCollectionType::class, ['entry_options' => ['choices' => $options['ingredient_choices']]])
            ->add('active', CheckboxType::class, ['label' => 'Activer sur la carte', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['ingredient_choices' => [], 'csrf_token_id' => 'create_dish']);
    }
}
