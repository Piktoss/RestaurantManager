<?php

declare(strict_types=1);

namespace App\Shared\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class RecipeCollectionType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'entry_type' => RecipeLineType::class, 'allow_add' => true, 'allow_delete' => true,
            'label' => 'Ingrédients de la recette', 'by_reference' => false,
            'constraints' => [new Assert\Count(min: 1, max: 100, minMessage: 'Ajoutez au moins un ingrédient.'), new Assert\Callback(
                static function (mixed $rows, ExecutionContextInterface $context): void {
                    $seen = [];
                    foreach ($rows ?? [] as $index => $row) {
                        $id = $row['ingredientId'] ?? null;
                        if ($id !== null && isset($seen[$id])) {
                            $context->buildViolation('Cet ingrédient est déjà présent.')->atPath('['.$index.'][ingredientId]')->addViolation();
                        }
                        $seen[$id] = true;
                    }
                },
            )],
        ]);
    }

    public function getParent(): string
    {
        return CollectionType::class;
    }

    /** @return array<int, string> */
    public static function quantities(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[$row['ingredientId']] = $row['quantity'];
        }

        return $lines;
    }
}
