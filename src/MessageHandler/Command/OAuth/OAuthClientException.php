<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\OAuth;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A command on an application, or on what was authorized to one, cannot
 * be carried out as asked. The message is for the logs; the pages show
 * the translated reason.
 */
final class OAuthClientException extends \DomainException implements TranslatableInterface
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
        return new self(\sprintf('%s %d not found.', $what, $id), 'oauth.refused.not_found');
    }

    public static function redirectUriRefused(string $uri): self
    {
        return new self(\sprintf('"%s" is not an address an application may be answered at.', $uri), 'oauth.refused.redirect_uri', ['%uri%' => $uri]);
    }

    public static function notDeclared(): self
    {
        return new self('Only an application an administrator declared is changed.', 'oauth.refused.not_declared');
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->reason, $this->parameters, null, $locale);
    }
}
