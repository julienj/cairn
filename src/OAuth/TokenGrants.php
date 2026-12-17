<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\OAuthToken;
use App\Repository\OAuthAuthorizationCodeRepository;
use App\Repository\OAuthClientRepository;
use App\Repository\OAuthGrantRepository;
use App\Repository\OAuthTokenRepository;
use App\Security\AccessControl;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the token endpoint does: a code becomes an authorization and its
 * first pair of tokens, a refresh token the next pair, and a token given
 * up ends its authorization. This is authenticating, not a command: what
 * is taken is taken in one statement, and a code or a refresh token shown
 * twice ends the authorization it belongs to, which the refusal that
 * follows must not undo (RFC 9700 §2.2.2 and §4.14.2).
 */
final class TokenGrants
{
    public function __construct(
        private readonly OAuthAuthorizationCodeRepository $codes,
        private readonly OAuthTokenRepository $tokens,
        private readonly OAuthGrantRepository $grants,
        private readonly OAuthClientRepository $clients,
        private readonly OAuthServer $server,
        private readonly AccessControl $access,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws OAuthError
     */
    public function grant(Request $request): IssuedTokens
    {
        return match ($request->request->get('grant_type')) {
            'authorization_code' => $this->exchange($request),
            'refresh_token' => $this->refresh($request),
            default => throw new OAuthError('unsupported_grant_type', 'The grants are authorization_code and refresh_token.'),
        };
    }

    /**
     * Ends the authorization a token is of (RFC 7009), whichever of the
     * pair is shown: an application that disconnects keeps nothing. A
     * token that is unknown, or not this application's to give up, is
     * left alone without a word.
     */
    public function revoke(Request $request): void
    {
        $secret = $request->request->getString('token');
        $token = $this->tokens->findOneByAccess($secret) ?? $this->tokens->findOneByRefresh($secret);
        if (null === $token) {
            return;
        }
        $client = $token->getGrant()->getClient();
        if ($client->isConfidential()) {
            try {
                $this->authenticate($request, $client);
            } catch (OAuthError) {
                return;
            }
        }
        $this->grants->end($token->getGrant());
    }

    private function exchange(Request $request): IssuedTokens
    {
        $secret = $request->request->getString('code');
        $verifier = $request->request->getString('code_verifier');
        if ('' === $secret || '' === $verifier) {
            throw new OAuthError('invalid_request', 'code and code_verifier are required.');
        }
        $now = $this->clock->now();
        $code = $this->codes->findOneBySecret($secret);
        if (null === $code) {
            throw OAuthError::invalidGrant('Unknown authorization code.');
        }
        if ($code->isConsumed()) {
            if (null !== $code->getGrant()) {
                $this->grants->end($code->getGrant());
            }
            throw OAuthError::invalidGrant('This authorization code was already used.');
        }
        if ($code->isExpired($now)) {
            throw OAuthError::invalidGrant('This authorization code has expired.');
        }

        $this->authenticate($request, $code->getClient());
        $redirectUri = $request->request->getString('redirect_uri');
        if ('' !== $redirectUri && $redirectUri !== $code->getRedirectUri()) {
            throw OAuthError::invalidGrant('redirect_uri is not the one the code was asked with.');
        }
        $resource = $request->request->getString('resource');
        if ('' !== $resource && $this->server->resourceNamed($resource) !== $code->getResource()) {
            throw new OAuthError('invalid_target', 'resource is not the one the code was asked for.');
        }
        if (!$code->isProvedBy($verifier)) {
            throw OAuthError::invalidGrant('code_verifier does not match the code_challenge.');
        }
        if (!$this->access->canUseApi($code->getUser())) {
            throw OAuthError::invalidGrant('This account may not use the API.');
        }
        if (!$this->codes->consume($code, $now)) {
            throw OAuthError::invalidGrant('This authorization code was already used.');
        }

        $grant = new OAuthGrant($code->getUser(), $code->getClient(), $code->getScope(), $code->getResource());
        $this->entityManager->persist($grant);
        $code->became($grant);

        return $this->issue($grant);
    }

    private function refresh(Request $request): IssuedTokens
    {
        $secret = $request->request->getString('refresh_token');
        if ('' === $secret) {
            throw new OAuthError('invalid_request', 'refresh_token is required.');
        }
        $now = $this->clock->now();
        $token = $this->tokens->findOneByRefresh($secret);
        if (null === $token) {
            throw OAuthError::invalidGrant('Unknown refresh token.');
        }
        $grant = $token->getGrant();
        if ($token->isRotated()) {
            $this->grants->end($grant);

            throw OAuthError::invalidGrant('This refresh token was already used.');
        }
        if ($token->isRefreshExpired($now)) {
            throw OAuthError::invalidGrant('This refresh token has expired.');
        }

        $this->authenticate($request, $grant->getClient());
        $scope = $request->request->getString('scope');
        if ('' !== $scope) {
            $asked = ApiTokenScope::ofNames($scope);
            if (null === $asked || !$grant->getScope()->allows($asked)) {
                throw new OAuthError('invalid_scope', 'The scope is more than what was authorized.');
            }
        }
        if (!$this->access->canUseApi($grant->getUser())) {
            throw OAuthError::invalidGrant('This account may not use the API.');
        }
        if (!$this->tokens->rotate($token, $now)) {
            $this->grants->end($grant);

            throw OAuthError::invalidGrant('This refresh token was already used.');
        }

        return $this->issue($grant);
    }

    private function issue(OAuthGrant $grant): IssuedTokens
    {
        $access = OpaqueSecret::generate(OpaqueSecret::ACCESS);
        $refresh = OpaqueSecret::generate(OpaqueSecret::REFRESH);
        $token = new OAuthToken($grant, $access, $refresh);
        $this->entityManager->persist($token);
        $this->entityManager->flush();
        $now = $this->clock->now();
        $this->clients->markUsed($grant->getClient(), $now);

        return new IssuedTokens($access, $refresh, $token->getAccessExpiresAt()->getTimestamp() - $now->getTimestamp(), $grant->getScope());
    }

    /**
     * The application says which it is, in the body or as the user of a
     * Basic authentication (RFC 6749 §2.3.1); one that holds a secret
     * shows it the same way.
     */
    private function authenticate(Request $request, OAuthClient $expected): void
    {
        $basic = $request->headers->has('PHP_AUTH_USER');
        $identifier = $basic ? urldecode((string) $request->getUser()) : $request->request->getString('client_id');
        $secret = $basic ? urldecode((string) $request->getPassword()) : $request->request->getString('client_secret');
        if ($identifier !== $expected->getIdentifier() || ($expected->isConfidential() && !$expected->holdsSecret($secret))) {
            throw OAuthError::invalidClient();
        }
    }
}
