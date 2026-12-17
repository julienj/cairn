<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiToken;
use App\Entity\Enum\OAuthResource;
use App\OAuth\OpaqueSecret;
use App\Repository\ApiTokenRepository;
use App\Repository\OAuthGrantRepository;
use App\Repository\OAuthTokenRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Authenticates a request of the `api` and `mcp` firewalls from its
 * bearer token, told by its shape: a personal token, neither revoked nor
 * expired, or the access token of an application its user authorized,
 * still good and asked for the resource the request is of (RFC 8707: a
 * token of the MCP server does not open the REST API). Either way the
 * user must still be allowed the API (AccessControl::canUseApi(); the
 * firewall's UserChecker refuses a deactivated account). Every refusal
 * reads the same from outside. What signed the request is left on it,
 * where accessOf() reads it.
 */
final class ApiTokenHandler implements AccessTokenHandlerInterface
{
    /** The request attribute holding the ApiAccess that authenticated it. */
    private const string ATTRIBUTE = '_api_access';

    /** How stale the last use of a token may get before it is written again. */
    private const string USE_PRECISION = '-1 hour';

    public function __construct(
        private readonly ApiTokenRepository $tokens,
        private readonly OAuthTokenRepository $oauthTokens,
        private readonly OAuthGrantRepository $grants,
        private readonly AccessControl $access,
        private readonly RequestStack $requests,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * What authenticated the request, null outside the API.
     */
    public static function accessOf(?Request $request): ?ApiAccess
    {
        $access = $request?->attributes->get(self::ATTRIBUTE);

        return $access instanceof ApiAccess ? $access : null;
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        // Nothing that is not shaped like a token of ours reaches the database.
        $access = match (1) {
            preg_match(ApiToken::PATTERN, $accessToken) => $this->ofPersonalToken($accessToken),
            preg_match(OpaqueSecret::ACCESS_PATTERN, $accessToken) => $this->ofApplication($accessToken),
            default => null,
        };
        if (null === $access || !$this->access->canUseApi($access->user)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        $this->requests->getMainRequest()?->attributes->set(self::ATTRIBUTE, $access);
        $user = $access->user;

        return new UserBadge($user->getUserIdentifier(), static fn () => $user);
    }

    private function ofPersonalToken(#[\SensitiveParameter] string $secret): ?ApiAccess
    {
        $now = $this->clock->now();
        $token = $this->tokens->findOneBySecret($secret);
        if (null === $token || !$token->isUsable($now)) {
            return null;
        }
        if ($this->isStale($token->getLastUsedAt(), $now)) {
            $this->tokens->markUsed($token, $now);
        }

        return ApiAccess::ofToken($token);
    }

    private function ofApplication(#[\SensitiveParameter] string $secret): ?ApiAccess
    {
        $now = $this->clock->now();
        $token = $this->oauthTokens->findOneByAccess($secret);
        $grant = $token?->getGrant();
        if (null === $token || null === $grant || !$token->opens($now)
            || $grant->getResource() !== OAuthResource::ofPath((string) $this->requests->getMainRequest()?->getPathInfo())) {
            return null;
        }
        if ($this->isStale($grant->getLastUsedAt(), $now)) {
            $this->grants->markUsed($grant, $now);
        }

        return ApiAccess::ofGrant($grant);
    }

    private function isStale(?\DateTimeImmutable $lastUsedAt, \DateTimeImmutable $now): bool
    {
        return null === $lastUsedAt || $lastUsedAt < $now->modify(self::USE_PRECISION);
    }
}
