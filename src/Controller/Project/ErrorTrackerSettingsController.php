<?php

declare(strict_types=1);

namespace App\Controller\Project;

use App\Controller\OpensDialog;
use App\Entity\ErrorTracker;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\Workspace;
use App\Form\ErrorTracker\ErrorTrackerData;
use App\Form\ErrorTracker\ErrorTrackerType;
use App\Message\Command\ErrorTracker\AddErrorTracker;
use App\Message\Command\ErrorTracker\RemoveErrorTracker;
use App\Message\CommandBus;
use App\MessageHandler\Command\ErrorTracker\ErrorTrackerException;
use App\Repository\ErrorTrackerRepository;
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
 * The error trackers of a project, for its managers: where each answers,
 * a dialog that declares one and one that asks again before it is removed,
 * each at an address of its own. The token is typed once and never shown.
 */
#[Route('/{workspaceKey}/{projectKey}/settings/error-trackers', requirements: ['workspaceKey' => Workspace::KEY_FORMAT, 'projectKey' => Project::KEY_FORMAT])]
#[IsGranted('error_tracker.manage', subject: 'project')]
final class ErrorTrackerSettingsController extends AbstractController
{
    use OpensDialog;

    public function __construct(
        private readonly CommandBus $commands,
        private readonly ErrorTrackerRepository $trackers,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'app_project_settings_error_trackers', methods: ['GET'])]
    public function list(#[CurrentProject] Project $project, Request $request): Response
    {
        return $this->renderList($request, $project, null);
    }

    #[Route('/new', name: 'app_project_settings_error_tracker_new', methods: ['GET', 'POST'])]
    public function new(#[CurrentProject] Project $project, #[CurrentUser] User $actor, Request $request): Response
    {
        $data = new ErrorTrackerData();
        $form = $this->createForm(ErrorTrackerType::class, $data, ['action' => $request->getRequestUri()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $tracker = $this->commands->dispatch(new AddErrorTracker((int) $actor->getId(), (int) $project->getId(), (string) $data->address, (string) $data->token));
                \assert($tracker instanceof ErrorTracker);
                $this->addFlash('success', $this->translator->trans('error_tracker.added', ['%origin%' => $tracker->getOrigin()]));

                return $this->redirectToRoute('app_project_settings_error_trackers', self::route($project));
            } catch (ErrorTrackerException $e) {
                $form->addError(new FormError($e->trans($this->translator)));
            }
        }

        return $this->renderList($request, $project, $form);
    }

    #[Route('/{tracker}/remove', name: 'app_project_settings_error_tracker_remove', requirements: ['tracker' => '\d+'], methods: ['GET'])]
    public function remove(#[CurrentProject] Project $project, #[MapEntity(id: 'tracker')] ErrorTracker $tracker, Request $request): Response
    {
        self::ofProject($tracker, $project);

        return $this->renderList($request, $project, null, $tracker);
    }

    #[Route('/{tracker}/delete', name: 'app_project_settings_error_tracker_delete', requirements: ['tracker' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit')]
    public function delete(#[CurrentProject] Project $project, #[MapEntity(id: 'tracker')] ErrorTracker $tracker, #[CurrentUser] User $actor): RedirectResponse
    {
        self::ofProject($tracker, $project);
        $origin = $tracker->getOrigin();
        $this->commands->dispatch(new RemoveErrorTracker((int) $actor->getId(), (int) $tracker->getId()));
        $this->addFlash('success', $this->translator->trans('error_tracker.removed', ['%origin%' => $origin]));

        return $this->redirectToRoute('app_project_settings_error_trackers', self::route($project));
    }

    /**
     * @param FormInterface<ErrorTrackerData>|null $form     the dialog that declares a tracker, when it is open
     * @param ErrorTracker|null                    $removing the tracker the dialog asks about, when that one is open
     */
    private function renderList(Request $request, Project $project, ?FormInterface $form, ?ErrorTracker $removing = null): Response
    {
        return $this->renderWithDialog($request, 'project/settings/error_trackers.html.twig', [
            'project' => $project,
            'form' => $form,
            'removing' => $removing,
        ], fn (): array => [
            'trackers' => $this->trackers->findByProject($project),
        ], $form);
    }

    private static function ofProject(ErrorTracker $tracker, Project $project): void
    {
        if ($tracker->getProject()->getId() !== $project->getId()) {
            throw new NotFoundHttpException(\sprintf('Tracker %d is not a tracker of %s.', $tracker->getId(), $project->getIssuePrefix()));
        }
    }

    /**
     * @return array{workspaceKey: string, projectKey: string}
     */
    private static function route(Project $project): array
    {
        return ['workspaceKey' => $project->getWorkspace()->getKey(), 'projectKey' => $project->getKey()];
    }
}
