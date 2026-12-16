<?php

declare(strict_types=1);

namespace App\OAuth;

use Symfony\Component\HttpFoundation\Response;

/**
 * A request the authorization server refuses, with the code OAuth names
 * the refusal by (RFC 6749 §4.1.2.1 and §5.2). An authorization request
 * that is refused once its application and its return address are known
 * carries that address: the answer goes back to the application. Without
 * one the refusal is shown to the person, never sent anywhere.
 */
final class OAuthError extends \RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $description,
        public readonly int $status = Response::HTTP_BAD_REQUEST,
        public readonly ?string $redirectUri = null,
        public readonly ?string $state = null,
    ) {
        parent::__construct($description);
    }

    public static function invalidClient(): self
    {
        return new self('invalid_client', 'Client authentication failed.', Response::HTTP_UNAUTHORIZED);
    }

    public static function invalidGrant(string $description): self
    {
        return new self('invalid_grant', $description);
    }

    /**
     * @return array{error: string, error_description: string}
     */
    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
