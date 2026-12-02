<?php

declare(strict_types=1);

namespace App\Shared\Form;

use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

final readonly class ActionForms
{
    public function __construct(private FormFactoryInterface $factory)
    {
    }

    public function builder(string $name, array $data = [], array $options = []): FormBuilderInterface
    {
        return $this->factory->createNamedBuilder($name, FormType::class, $data, $options + ['csrf_token_id' => $name]);
    }

    public function button(string $name, string $action = ''): FormInterface
    {
        return $this->builder($name, [], ['action' => $action])->getForm();
    }
}
