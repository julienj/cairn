<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the instance is as an authorization server: its issuer, the
 * addresses of its endpoints and the identifiers of the two resources its
 * tokens open. The one place that says so, and it reads the address the
 * instance is configured with (DEFAULT_URI), never the host of a request:
 * the metadata is public, and the resource kept with a code must be the
 * one compared at the token endpoint whatever name the request came by.
 */
final class OAuthServer
{
    public function __construct(
        #[Autowire(env: 'DEFAULT_URI')]
        private readonly string $defaultUri,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function issuer(): string
    {
        return rtrim($this->defaultUri, '/');
    }

    public function identifierOf(OAuthResource $resource): string
    {
        return $this->issuer().$resource->path();
    }

    /**
     * The resource a `resource` parameter names (RFC 8707), null when it
     * is none of ours.
     */
    public function resourceNamed(string $identifier): ?OAuthResource
    {
        foreach (OAuthResource::cases() as $resource) {
            if (rtrim($identifier, '/') === $this->identifierOf($resource)) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * The return address of an application with the answer it is given,
     * signed with the issuer (RFC 9207).
     *
     * @param array<string, ?string> $answer
     */
    public function answer(string $redirectUri, array $answer): string
    {
        $answer = array_filter([...$answer, 'iss' => $this->issuer()], static fn (?string $value): bool => null !== $value);

        return $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($answer);
    }

    /**
     * The metadata of the authorization server (RFC 8414).
     *
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return [
            'issuer' => $this->issuer(),
            'authorization_endpoint' => $this->url('app_oauth_authorize'),
            'token_endpoint' => $this->url('app_oauth_token'),
            'registration_endpoint' => $this->url('app_oauth_register'),
            'revocation_endpoint' => $this->url('app_oauth_revoke'),
            'scopes_supported' => array_column(ApiTokenScope::cases(), 'value'),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => true,
        ];
    }

    private function url(string $route): string
    {
        return $this->issuer().$this->urls->generate($route);
    }
}
