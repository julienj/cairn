<?php

declare(strict_types=1);

namespace App\Controller\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\User;
use App\Message\Command\OAuth\AuthorizeOAuthClient;
use App\Message\CommandBus;
use App\OAuth\AuthorizationRequests;
use App\OAuth\OAuthError;
use App\OAuth\OAuthServer;
use App\OAuth\RedirectUris;
use App\Security\AccessControl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Where an application sends a person to ask for their agreement
 * (RFC 6749 §4.1): a page of the application like another, so whoever is
 * not signed in goes through the sign-in page, its identity provider and
 * its second factor first, and a remembered session signs in again. The
 * person is asked every time, and may give less than what is asked. The
 * form carries the request back, and it is checked again: nothing it says
 * is taken for checked.
 */
#[Route('/oauth/authorize')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class AuthorizationController extends AbstractController
{
    public function __construct(
        private readonly AuthorizationRequests $requests,
        private readonly OAuthServer $server,
        private readonly AccessControl $access,
        private readonly CommandBus $commands,
    ) {
    }

    #[Route('', name: 'app_oauth_authorize', methods: ['GET'])]
    public function ask(#[CurrentUser] User $user, Request $request): Response
    {
        // Before the request is read: checking it may fetch the document of an application.
        if (!$this->access->canUseApi($user)) {
            return $this->notAllowed();
        }
        try {
            $asked = $this->requests->check($request->query->all());
        } catch (OAuthError $e) {
            return $this->refuse($e);
        }

        return $this->render('oauth/consent.html.twig', [
            'asked' => $asked,
            'destination' => RedirectUris::destination($asked->redirectUri),
            'parameters' => $request->query->all(),
        ]);
    }

    #[Route('', name: 'app_oauth_authorize_decide', methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function decide(#[CurrentUser] User $user, Request $request): Response
    {
        if (!$this->access->canUseApi($user)) {
            return $this->notAllowed();
        }
        try {
            $asked = $this->requests->check($request->request->all());
        } catch (OAuthError $e) {
            return $this->refuse($e);
        }
        if ('allow' !== $request->request->get('decision')) {
            return $this->redirect($this->server->answer($asked->redirectUri, ['error' => 'access_denied', 'error_description' => 'The request was denied.', 'state' => $asked->state]));
        }

        // The person gives what was asked, or reading only: never more.
        $scope = ApiTokenScope::Read->value === $request->request->get('grant') ? ApiTokenScope::Read : $asked->scope;
        $code = $this->commands->dispatch(new AuthorizeOAuthClient((int) $user->getId(), (int) $asked->client->getId(), $asked->redirectUri, $scope, $asked->resource, $asked->codeChallenge));
        \assert(\is_string($code));

        return $this->redirect($this->server->answer($asked->redirectUri, ['code' => $code, 'state' => $asked->state]));
    }

    private function notAllowed(): Response
    {
        return $this->render('oauth/refused.html.twig', ['reason' => 'oauth.consent.not_allowed'], new Response(null, Response::HTTP_FORBIDDEN));
    }

    /**
     * A refusal goes back to the application once its return address is
     * known to be its own; before that the person reads it here.
     */
    private function refuse(OAuthError $e): Response
    {
        if (null !== $e->redirectUri) {
            return $this->redirect($this->server->answer($e->redirectUri, ['error' => $e->error, 'error_description' => $e->getMessage(), 'state' => $e->state]));
        }

        return $this->render('oauth/refused.html.twig', ['reason' => 'oauth.consent.invalid'], new Response(null, Response::HTTP_BAD_REQUEST));
    }
}
