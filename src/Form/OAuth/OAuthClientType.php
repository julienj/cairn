<?php

declare(strict_types=1);

namespace App\Form\OAuth;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<OAuthClientData>
 */
final class OAuthClientType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'admin.application.name',
                'help' => 'admin.application.name_help',
            ])
            ->add('redirectUris', TextareaType::class, [
                'label' => 'admin.application.redirect_uris',
                'help' => 'admin.application.redirect_uris_help',
                'attr' => ['rows' => 3, 'spellcheck' => 'false', 'class' => 'font-mono'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => OAuthClientData::class]);
    }

    public function getBlockPrefix(): string
    {
        return 'application';
    }
}
