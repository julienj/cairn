<?php

declare(strict_types=1);

namespace App\Controller\OAuth;

use App\OAuth\OAuthServer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where an application reads how to ask for an authorization (RFC 8414).
 * Public, and answered at the address of OpenID Connect discovery too,
 * which is the only one some assistants try: what they read there is the
 * same. The metadata of the two resources (RFC 9728) is served by their
 * firewalls.
 */
final class MetadataController
{
    #[Route('/.well-known/oauth-authorization-server', name: 'app_oauth_metadata', methods: ['GET'])]
    #[Route('/.well-known/openid-configuration', name: 'app_oauth_metadata_openid', methods: ['GET'])]
    public function __invoke(OAuthServer $server): JsonResponse
    {
        return new JsonResponse($server->metadata());
    }
}
