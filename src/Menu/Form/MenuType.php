<?php

declare(strict_types=1);

namespace App\Menu\Form;

use App\Shared\Form\DecimalType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class MenuType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = [];
        $categories = [];
        foreach ($options['dishes'] as $dish) {
            $state = !$dish['is_active'] ? ' · inactif' : (!$dish['is_available'] ? ' · stock insuffisant' : '');
            $label = $dish['name'].$state.' (#'.$dish['id'].')';
            $choices[$label] = (int) $dish['id'];
            $categories[(int) $dish['id']] = array_search($dish['category'], DishType::CATEGORIES, true);
        }
        $builder->add('name', TextType::class, ['label' => 'Nom du menu', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)]])
            ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false])
            ->add('price', DecimalType::class, ['label' => 'Prix fixe · MAD', 'positive' => false, 'scale' => 2])
            ->add('dishes', ChoiceType::class, ['label' => 'Plats proposés · une option par catégorie au minimum pour activer', 'choices' => $choices, 'multiple' => true, 'expanded' => true, 'group_by' => static fn (int $id): string => $categories[$id]])
            ->add('active', CheckboxType::class, ['label' => 'Activer le menu', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['dishes' => [], 'csrf_token_id' => 'save_menu']);
    }
}
