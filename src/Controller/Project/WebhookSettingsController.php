<?php

declare(strict_types=1);

namespace App\Controller\Project;

use App\Controller\OpensDialog;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\Webhook;
use App\Entity\Workspace;
use App\Form\Webhook\WebhookData;
use App\Form\Webhook\WebhookType;
use App\Message\Command\Webhook\AddWebhook;
use App\Message\Command\Webhook\PingWebhook;
use App\Message\Command\Webhook\RemoveWebhook;
use App\Message\Command\Webhook\UpdateWebhook;
use App\Message\CommandBus;
use App\MessageHandler\Command\Webhook\WebhookException;
use App\Repository\TrackerRepository;
use App\Repository\WebhookDeliveryRepository;
use App\Repository\WebhookRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The webhooks of a project, for its manager: the list, a dialog that
 * declares one, and the page of each, which holds its secret, its latest
 * deliveries and the dialogs that change or remove it, each at an address
 * of its own that renders its page with the dialog open.
 */
#[Route('/{workspaceKey}/{projectKey}/settings', requirements: ['workspaceKey' => Workspace::KEY_FORMAT, 'projectKey' => Project::KEY_FORMAT])]
#[IsGranted('webhook.manage', subject: 'project')]
final class WebhookSettingsController extends AbstractController
{
    use OpensDialog;

    public function __construct(
        private readonly CommandBus $commands,
        private readonly WebhookRepository $webhooks,
        private readonly WebhookDeliveryRepository $deliveries,
        private readonly TrackerRepository $trackers,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/webhooks', name: 'app_project_settings_webhooks', methods: ['GET'])]
    public function list(#[CurrentProject] Project $project, Request $request): Response
    {
        return $this->renderList($request, $project, null);
    }

    #[Route('/webhooks/new', name: 'app_project_settings_webhook_new', methods: ['GET', 'POST'])]
    public function new(#[CurrentProject] Project $project, #[CurrentUser] User $actor, Request $request): Response
    {
        $data = new WebhookData();
        $form = $this->form($project, $data, $request);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $webhook = $this->commands->dispatch(new AddWebhook((int) $actor->getId(), (int) $project->getId(), (string) $data->url, $data->events, $data->tracker));
                \assert($webhook instanceof Webhook);
                $this->addFlash('success', $this->translator->trans('webhook.added'));

                return $this->redirectToRoute('app_project_settings_webhook', self::route($project) + ['webhook' => $webhook->getId()]);
            } catch (WebhookException $e) {
                $form->addError(new FormError($e->trans($this->translator)));
            }
        }

        return $this->renderList($request, $project, $form);
    }

    #[Route('/webhook/{webhook}', name: 'app_project_settings_webhook', requirements: ['webhook' => '\d+'], methods: ['GET'])]
    public function show(#[CurrentProject] Project $project, #[MapEntity(id: 'webhook')] Webhook $webhook, Request $request): Response
    {
        return $this->renderOne($request, $project, self::ofProject($webhook, $project));
    }

    #[Route('/webhook/{webhook}/edit', name: 'app_project_settings_webhook_edit', requirements: ['webhook' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(#[CurrentProject] Project $project, #[MapEntity(id: 'webhook')] Webhook $webhook, #[CurrentUser] User $actor, Request $request): Response
    {
        self::ofProject($webhook, $project);
        $data = WebhookData::of($webhook);
        $form = $this->form($project, $data, $request);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->commands->dispatch(new UpdateWebhook((int) $actor->getId(), (int) $webhook->getId(), (string) $data->url, $data->events, $data->tracker ?? UpdateWebhook::ANY_TRACKER));
                $this->addFlash('success', $this->translator->trans('webhook.updated'));

                return $this->redirectToRoute('app_project_settings_webhook', self::route($project) + ['webhook' => $webhook->getId()]);
            } catch (WebhookException $e) {
                $form->addError(new FormError($e->trans($this->translator)));
            }
        }

        return $this->renderOne($request, $project, $webhook, $form);
    }

    /**
     * The dialog that asks again before a webhook is removed.
     */
    #[Route('/webhook/{webhook}/remove', name: 'app_project_settings_webhook_remove', requirements: ['webhook' => '\d+'], methods: ['GET'])]
    public function remove(#[CurrentProject] Project $project, #[MapEntity(id: 'webhook')] Webhook $webhook, Request $request): Response
    {
        return $this->renderOne($request, $project, self::ofProject($webhook, $project), null, true);
    }

    #[Route('/webhook/{webhook}/delete', name: 'app_project_settings_webhook_delete', requirements: ['webhook' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function delete(#[CurrentProject] Project $project, #[MapEntity(id: 'webhook')] Webhook $webhook, #[CurrentUser] User $actor): RedirectResponse
    {
        self::ofProject($webhook, $project);
        $this->commands->dispatch(new RemoveWebhook((int) $actor->getId(), (int) $webhook->getId()));
        $this->addFlash('success', $this->translator->trans('webhook.removed'));

        return $this->redirectToRoute('app_project_settings_webhooks', self::route($project));
    }

    #[Route('/webhook/{webhook}/{action}', name: 'app_project_settings_webhook_switch', requirements: ['webhook' => '\d+', 'action' => 'activate|deactivate'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function switch(#[CurrentProject] Project $project, #[MapEntity(id: 'webhook')] Webhook $webhook, string $action, #[CurrentUser] User $actor, Request $request): RedirectResponse
    {
        self::ofProject($webhook, $project);
        $this->commands->dispatch(new UpdateWebhook((int) $actor->getId(), (int) $webhook->getId(), active: 'activate' === $action));
        $this->addFlash('success', $this->translator->trans('activate' === $action ? 'webhook.activated' : 'webhook.deactivated'));

        return $this->back($request, $project, $webhook);
    }

    /**
     * Gives the webhook a new secret: the receiver must be given it, and refuses what is signed with the old one.
     */
    #[Route('/webhook/{webhook}/secret', name: 'app_project_settings_webhook_secret', requirements: ['webhook' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function regenerateSecret(#[CurrentProject] Project $project, #[MapEntity(id: 'webhook')] Webhook $webhook, #[CurrentUser] User $actor): RedirectResponse
    {
        self::ofProject($webhook, $project);
        $this->commands->dispatch(new UpdateWebhook((int) $actor->getId(), (int) $webhook->getId(), regenerateSecret: true));
        $this->addFlash('success', $this->translator->trans('webhook.secret_regenerated'));

        return $this->redirectToRoute('app_project_settings_webhook', self::route($project) + ['webhook' => $webhook->getId()]);
    }

    #[Route('/webhook/{webhook}/test', name: 'app_project_settings_webhook_test', requirements: ['webhook' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function test(#[CurrentProject] Project $project, #[MapEntity(id: 'webhook')] Webhook $webhook, #[CurrentUser] User $actor): RedirectResponse
    {
        self::ofProject($webhook, $project);
        $this->commands->dispatch(new PingWebhook((int) $actor->getId(), (int) $webhook->getId()));
        $this->addFlash('success', $this->translator->trans('webhook.pinged'));

        return $this->redirectToRoute('app_project_settings_webhook', self::route($project) + ['webhook' => $webhook->getId()]);
    }

    /**
     * @return FormInterface<WebhookData>
     */
    private function form(Project $project, WebhookData $data, Request $request): FormInterface
    {
        $trackers = [];
        foreach ($this->trackers->findByProject($project) as $tracker) {
            $trackers[(int) $tracker->getId()] = $tracker->getName();
        }

        // sent to the address of the dialog, not to the page it is loaded over
        return $this->createForm(WebhookType::class, $data, ['action' => $request->getRequestUri(), 'trackers' => $trackers]);
    }

    /**
     * @param FormInterface<WebhookData>|null $form the dialog that declares a webhook, when it is open
     */
    private function renderList(Request $request, Project $project, ?FormInterface $form): Response
    {
        return $this->renderWithDialog($request, 'project/settings/webhooks.html.twig', [
            'project' => $project,
            'form' => $form,
        ], fn (): array => [
            'webhooks' => $this->webhooks->findByProject($project),
            'latest' => $this->latestDeliveries($project),
        ], $form);
    }

    /**
     * @param FormInterface<WebhookData>|null $form     the dialog that changes the webhook, when it is open
     * @param bool                            $removing whether the dialog that asks again before removing it is open
     */
    private function renderOne(Request $request, Project $project, Webhook $webhook, ?FormInterface $form = null, bool $removing = false): Response
    {
        return $this->renderWithDialog($request, 'project/settings/webhook.html.twig', [
            'project' => $project,
            'webhook' => $webhook,
            'form' => $form,
            'removing' => $removing,
        ], fn (): array => [
            'deliveries' => $this->deliveries->findLatest($webhook),
        ], $form);
    }

    /**
     * The latest attempt of each webhook of the project, by webhook id.
     *
     * @return array<int, \App\Entity\WebhookDelivery>
     */
    private function latestDeliveries(Project $project): array
    {
        $latest = [];
        foreach ($this->webhooks->findByProject($project) as $webhook) {
            $last = $this->deliveries->findLatest($webhook, 1)[0] ?? null;
            if (null !== $last) {
                $latest[(int) $webhook->getId()] = $last;
            }
        }

        return $latest;
    }

    /**
     * Where a switch was made: the list, or the page of the webhook.
     */
    private function back(Request $request, Project $project, Webhook $webhook): RedirectResponse
    {
        return 'list' === $request->request->getString('from')
            ? $this->redirectToRoute('app_project_settings_webhooks', self::route($project))
            : $this->redirectToRoute('app_project_settings_webhook', self::route($project) + ['webhook' => $webhook->getId()]);
    }

    private static function ofProject(Webhook $webhook, Project $project): Webhook
    {
        if ($webhook->getProject()->getId() !== $project->getId()) {
            throw new NotFoundHttpException(\sprintf('Webhook %d is not a webhook of %s.', $webhook->getId(), $project->getIssuePrefix()));
        }

        return $webhook;
    }

    /**
     * @return array{workspaceKey: string, projectKey: string}
     */
    private static function route(Project $project): array
    {
        return ['workspaceKey' => $project->getWorkspace()->getKey(), 'projectKey' => $project->getKey()];
    }
}
