<?php

declare(strict_types=1);

namespace App\Controller\OAuth;

use App\OAuth\ClientRegistration;
use App\OAuth\OAuthError;
use App\OAuth\TokenGrants;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What an application calls by itself, with no session and no user: the
 * token endpoint (RFC 6749 §3.2), the one that gives a token up
 * (RFC 7009) and the one where it registers (RFC 7591). Public: each
 * authenticates the application its own way, and Security/OAuthRateLimiter
 * keeps them to their pace.
 */
final class TokenController
{
    #[Route('/oauth/token', name: 'app_oauth_token', methods: ['POST'])]
    public function token(Request $request, TokenGrants $grants): JsonResponse
    {
        try {
            $response = new JsonResponse($grants->grant($request)->toArray());
        } catch (OAuthError $e) {
            $response = new JsonResponse($e->toArray(), $e->status);
            if (Response::HTTP_UNAUTHORIZED === $e->status) {
                $response->headers->set('WWW-Authenticate', 'Basic realm="OAuth"');
            }
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Always answers the same, so that nobody learns which tokens exist.
     */
    #[Route('/oauth/revoke', name: 'app_oauth_revoke', methods: ['POST'])]
    public function revoke(Request $request, TokenGrants $grants): Response
    {
        $grants->revoke($request);

        return new Response();
    }

    #[Route('/oauth/register', name: 'app_oauth_register', methods: ['POST'])]
    public function register(Request $request, ClientRegistration $registration): JsonResponse
    {
        try {
            $response = new JsonResponse($registration->register(json_decode($request->getContent(), true, 16)), Response::HTTP_CREATED);
        } catch (OAuthError $e) {
            $response = new JsonResponse($e->toArray(), $e->status);
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
