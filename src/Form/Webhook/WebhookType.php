<?php

declare(strict_types=1);

namespace App\Form\Webhook;

use App\Entity\Enum\WebhookEvent;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A webhook of a project: its address, the events it is called for and the
 * category it is limited to, among those of the project (`trackers`, name
 * by id: two categories may bear the same name, the label is only content).
 *
 * @extends AbstractType<WebhookData>
 */
final class WebhookType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('url', TextType::class, [
                'label' => 'webhook.form.url',
                'help' => 'webhook.form.url_help',
                'attr' => ['placeholder' => 'https://', 'inputmode' => 'url', 'autocomplete' => 'off', 'spellcheck' => 'false'],
            ])
            ->add('events', EnumType::class, [
                'class' => WebhookEvent::class,
                'choices' => WebhookEvent::subscribable(),
                'choice_label' => static fn (WebhookEvent $event): string => 'webhook.event.'.$event->value,
                'multiple' => true,
                'expanded' => true,
                'label' => 'webhook.form.events',
                'help' => 'webhook.form.events_help',
            ])
            ->add('tracker', ChoiceType::class, [
                'choices' => array_flip($options['trackers']),
                'choice_translation_domain' => false,
                'placeholder' => 'webhook.form.all_trackers',
                'required' => false,
                'label' => 'webhook.form.tracker',
                'help' => 'webhook.form.tracker_help',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => WebhookData::class, 'trackers' => []]);
        $resolver->setAllowedTypes('trackers', 'array');
    }
}
