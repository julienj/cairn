<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Message\Command\OAuth\RevokeOAuthGrant;
use App\Message\CommandBus;
use App\MessageHandler\Command\OAuth\OAuthClientException;
use App\Repository\OAuthGrantRepository;
use App\Security\AccessControl;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The applications the signed-in user authorized to call the API in their
 * name, with what each may do, and the way to take it back. For the
 * users who may use the API (AccessControl::canUseApi()).
 */
#[Route('/account/applications')]
final class AuthorizedApplicationsController extends AbstractController
{
    public function __construct(
        private readonly CommandBus $commands,
        private readonly AccessControl $access,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'app_account_applications', methods: ['GET'])]
    public function list(#[CurrentUser] User $user, OAuthGrantRepository $grants): Response
    {
        $this->denyUnlessApiUser($user);

        return $this->render('account/applications.html.twig', ['grants' => $grants->findByUser($user)]);
    }

    #[Route('/{grant}/revoke', name: 'app_account_application_revoke', requirements: ['grant' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function revoke(#[CurrentUser] User $user, #[MapEntity(id: 'grant')] OAuthGrant $grant): Response
    {
        $this->denyUnlessApiUser($user);
        $name = $grant->getClient()->getName();
        try {
            $this->commands->dispatch(new RevokeOAuthGrant((int) $user->getId(), (int) $grant->getId()));
            $this->addFlash('success', $this->translator->trans('authorized_application.revoked', ['%name%' => $name]));
        } catch (OAuthClientException) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('app_account_applications');
    }

    private function denyUnlessApiUser(User $user): void
    {
        if (!$this->access->canUseApi($user)) {
            throw $this->createAccessDeniedException('The API is for internal users.');
        }
    }
}
