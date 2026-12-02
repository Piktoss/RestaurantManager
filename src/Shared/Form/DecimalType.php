<?php

declare(strict_types=1);

namespace App\Shared\Form;

use App\Shared\Service\Decimal;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Text transport keeps decimal strings exact, including on a French keyboard. */
final class DecimalType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?string $value): ?string => $value,
            static fn (?string $value): ?string => $value === null ? null : str_replace(',', '.', trim($value)),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['positive' => true, 'scale' => 3, 'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off']]);
        $resolver->setAllowedTypes('positive', 'bool');
        $resolver->setAllowedTypes('scale', 'int');
        $resolver->setNormalizer('constraints', static function (Options $options, mixed $constraints): array {
            return [...(array) $constraints, new Assert\NotBlank(message: 'Saisissez une valeur.'), new Assert\Callback(
                static function (mixed $value, ExecutionContextInterface $context) use ($options): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    try {
                        $rounded = Decimal::storage($value, 20, $options['scale']);
                        if (Decimal::compare($value, '0') < 0 || ($options['positive'] && Decimal::compare($rounded, '0') <= 0)) {
                            $context->buildViolation($options['positive'] ? 'Saisissez une quantité strictement positive.' : 'Saisissez une valeur positive ou nulle.')->addViolation();
                        }
                    } catch (\InvalidArgumentException|\OverflowException|\TypeError) {
                        $context->buildViolation('Saisissez un nombre décimal valide, dans les limites autorisées.')->addViolation();
                    }
                },
            )];
        });
    }

    public function getParent(): string
    {
        return TextType::class;
    }
}
