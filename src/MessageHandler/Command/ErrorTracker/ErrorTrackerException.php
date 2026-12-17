<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\ErrorTracker;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A command on the error trackers of a project cannot be carried out as
 * asked. The message is for the logs; the page shows the translated reason.
 */
final class ErrorTrackerException extends \DomainException implements TranslatableInterface
{
    /**
     * @param array<string, string> $parameters
     */
    private function __construct(
        string $message,
        private readonly string $reason,
        private readonly array $parameters = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $what, int $id): self
    {
        return new self(\sprintf('%s %d not found.', $what, $id), 'project.settings.refused.not_found');
    }

    public static function notAnOrigin(string $address): self
    {
        return new self(\sprintf('"%s" is not the address of a tracker.', $address), 'error_tracker.refused.not_an_origin');
    }

    public static function taken(string $origin): self
    {
        return new self(\sprintf('The project already has the tracker %s.', $origin), 'error_tracker.refused.taken', ['%origin%' => $origin]);
    }

    public static function unknownTracker(): self
    {
        return new self('The project declares no tracker for this error.', 'error_tracker.refused.unknown_tracker');
    }

    public static function unreadable(): self
    {
        return new self('The tracker did not answer.', 'error_tracker.refused.unreadable');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->reason, $this->parameters, null, $locale);
    }
}
