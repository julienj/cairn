<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Issue;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An item of the description cannot be ticked as asked. The message is
 * for the logs; the description shows the translated reason.
 */
final class IssueTaskException extends \DomainException implements TranslatableInterface
{
    private function __construct(string $message, private readonly string $reason)
    {
        parent::__construct($message);
    }

    /** The description was rewritten since it was read. */
    public static function changed(int $line): self
    {
        return new self(\sprintf('The item to tick on line %d is not the one that was read.', $line), 'issue.task.refused.changed');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->reason, [], null, $locale);
    }
}
