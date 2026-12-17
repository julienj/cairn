<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Issue;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An error cannot be attached or taken off as asked. The message is for
 * the logs; the errors block of the issue shows the translated reason.
 */
final class ErrorReferenceException extends \DomainException implements TranslatableInterface
{
    private function __construct(
        string $message,
        private readonly string $reason,
    ) {
        parent::__construct($message);
    }

    public static function notFound(int $id): self
    {
        return new self(\sprintf('Error %d not found.', $id), 'issue.errors.refused.not_found');
    }

    public static function alreadyAttached(string $key, string $url): self
    {
        return new self(\sprintf('%s already holds %s.', $key, $url), 'issue.errors.refused.already');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->reason, [], null, $locale);
    }
}
