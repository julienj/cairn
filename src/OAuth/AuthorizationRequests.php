<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;

/**
 * Checks an authorization request (RFC 6749 §4.1.1, PKCE with S256 only,
 * RFC 8707) in the order OAuth 2.1 asks for: the application and its
 * return address first, and only once both are known may a refusal be
 * sent back there.
 */
final class AuthorizationRequests
{
    public function __construct(
        private readonly Clients $clients,
        private readonly OAuthServer $server,
    ) {
    }

    /**
     * @param array<array-key, mixed> $parameters the query of the request, or the fields the consent form carried back
     *
     * @throws OAuthError
     */
    public function check(array $parameters): AuthorizationRequest
    {
        // The consent form carries every parameter back, the absent ones as empty fields.
        $read = static fn (string $name): ?string => \is_string($parameters[$name] ?? null) && '' !== $parameters[$name] ? $parameters[$name] : null;

        $client = null === $read('client_id') ? null : $this->clients->find($read('client_id'));
        if (null === $client) {
            throw new OAuthError('invalid_request', 'Unknown application.');
        }
        $redirectUri = $read('redirect_uri');
        if (null === $redirectUri || !RedirectUris::matches($client, $redirectUri)) {
            throw new OAuthError('invalid_request', 'The return address is not one of this application.');
        }

        $state = $read('state');
        $refuse = static fn (string $error, string $description): OAuthError => new OAuthError($error, $description, redirectUri: $redirectUri, state: $state);

        if ('code' !== $read('response_type')) {
            throw $refuse('unsupported_response_type', 'Only response_type=code is supported.');
        }
        $challenge = $read('code_challenge');
        if (null === $challenge || 'S256' !== $read('code_challenge_method') || 1 !== preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
            throw $refuse('invalid_request', 'A PKCE code_challenge with the S256 method is required.');
        }
        $scope = null === $read('scope') ? ApiTokenScope::Write : ApiTokenScope::ofNames($read('scope'));
        if (null === $scope) {
            throw $refuse('invalid_scope', 'The scopes are read and write.');
        }
        $resource = null === $read('resource') ? OAuthResource::Api : $this->server->resourceNamed($read('resource'));
        if (null === $resource) {
            throw $refuse('invalid_target', 'The resource is not one of this server.');
        }

        return new AuthorizationRequest($client, $redirectUri, $scope, $resource, $challenge, $state);
    }
}
