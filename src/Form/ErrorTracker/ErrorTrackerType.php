<?php

declare(strict_types=1);

namespace App\Form\ErrorTracker;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * An error tracker of a project: where it answers and the token Cairn reads
 * it with.
 *
 * @extends AbstractType<ErrorTrackerData>
 */
final class ErrorTrackerType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('address', TextType::class, [
                'label' => 'error_tracker.form.address',
                'help' => 'error_tracker.form.address_help',
                'attr' => ['placeholder' => 'https://', 'inputmode' => 'url', 'autocomplete' => 'off'],
            ])
            ->add('token', PasswordType::class, [
                'label' => 'error_tracker.form.token',
                'help' => 'error_tracker.form.token_help',
                'always_empty' => true,
                'attr' => ['autocomplete' => 'off'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ErrorTrackerData::class]);
    }
}
