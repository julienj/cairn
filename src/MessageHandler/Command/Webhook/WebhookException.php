<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Webhook;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A command on the webhooks of a project cannot be carried out as asked.
 * The message is for the logs; the page shows the translated reason.
 */
final class WebhookException extends \DomainException implements TranslatableInterface
{
    private function __construct(
        string $message,
        private readonly string $reason,
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $what, int $id): self
    {
        return new self(\sprintf('%s %d not found.', $what, $id), 'project.settings.refused.not_found');
    }

    public static function invalidUrl(string $url): self
    {
        return new self(\sprintf('"%s" is not an address of the web.', $url), 'webhook.refused.invalid_url');
    }

    public static function noEvent(): self
    {
        return new self('A webhook needs at least one event.', 'webhook.refused.no_event');
    }

    public static function notSubscribable(string $event): self
    {
        return new self(\sprintf('Nobody subscribes to "%s".', $event), 'webhook.refused.no_event');
    }

    public static function foreignTracker(): self
    {
        return new self('The category is not one of the project.', 'webhook.refused.foreign_tracker');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->reason, [], null, $locale);
    }
}
