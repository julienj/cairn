<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Enum\OAuthClientOrigin;
use App\Entity\OAuthClient;
use App\Form\OAuth\OAuthClientData;
use App\Form\OAuth\OAuthClientType;
use App\Message\Command\OAuth\CreateOAuthClient;
use App\Message\Command\OAuth\DeleteOAuthClient;
use App\Message\Command\OAuth\NewOAuthClient;
use App\Message\Command\OAuth\UpdateOAuthClient;
use App\Message\CommandBus;
use App\MessageHandler\Command\OAuth\OAuthClientException;
use App\Repository\OAuthClientRepository;
use App\Repository\OAuthGrantRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The applications users may authorize to call the API in their name:
 * those an administrator declares here, with a secret shown once on the
 * page that follows, and those that registered themselves, listed so that
 * they can be looked at and deleted. Deleting one ends everything that
 * was authorized to it.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/applications')]
final class ApplicationController extends AbstractController
{
    /** The flash carrying the secret of the application just declared to the next page, read by the template only. */
    private const string SECRET_FLASH = 'oauth_client_secret';

    public function __construct(
        private readonly CommandBus $commands,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'app_admin_applications', methods: ['GET'])]
    public function list(OAuthClientRepository $clients, OAuthGrantRepository $grants): Response
    {
        return $this->render('admin/applications.html.twig', [
            'clients' => $clients->findAllOrdered(),
            'grants' => $grants->countByClient(),
        ]);
    }

    #[Route('/new', name: 'app_admin_application_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $data = new OAuthClientData();
        $form = $this->createForm(OAuthClientType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $new = $this->commands->dispatch(new CreateOAuthClient((string) $data->name, $data->redirectUriList()));
                \assert($new instanceof NewOAuthClient);
                $this->addFlash(self::SECRET_FLASH, $new->secret);

                return $this->redirectToRoute('app_admin_application', ['id' => $new->client->getId()]);
            } catch (OAuthClientException $e) {
                $form->addError(new FormError($e->trans($this->translator)));
            }
        }

        return $this->render('admin/application_new.html.twig', ['form' => $form], new Response(null, $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}', name: 'app_admin_application', requirements: ['id' => '\\d+'], methods: ['GET', 'POST'])]
    public function show(#[MapEntity] OAuthClient $client, Request $request, OAuthGrantRepository $grants): Response
    {
        $form = null;
        if (OAuthClientOrigin::Admin === $client->getOrigin()) {
            $data = new OAuthClientData();
            $data->name = $client->getName();
            $data->redirectUris = implode("\n", $client->getRedirectUris());
            $form = $this->createForm(OAuthClientType::class, $data);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                try {
                    $this->commands->dispatch(new UpdateOAuthClient((int) $client->getId(), (string) $data->name, $data->redirectUriList()));
                    $this->addFlash('success', $this->translator->trans('admin.saved'));

                    return $this->redirectToRoute('app_admin_application', ['id' => $client->getId()]);
                } catch (OAuthClientException $e) {
                    $form->addError(new FormError($e->trans($this->translator)));
                }
            }
        }

        return $this->render('admin/application.html.twig', [
            'client' => $client,
            'grants' => $grants->countOfClient($client),
            'form' => $form,
        ], new Response(null, true === $form?->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/delete', name: 'app_admin_application_delete', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function delete(#[MapEntity] OAuthClient $client): RedirectResponse
    {
        $name = $client->getName();
        $this->commands->dispatch(new DeleteOAuthClient((int) $client->getId()));
        $this->addFlash('success', $this->translator->trans('admin.application.deleted', ['%name%' => $name]));

        return $this->redirectToRoute('app_admin_applications');
    }
}
