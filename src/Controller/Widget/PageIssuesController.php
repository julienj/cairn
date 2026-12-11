<?php

declare(strict_types=1);

namespace App\Controller\Widget;

use App\Controller\Project\CurrentProject;
use App\Entity\Enum\PlaceStatus;
use App\Entity\Issue;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\Workspace;
use App\Message\Query\Issue\SearchIssues;
use App\Message\QueryBus;
use App\Repository\Pagination;
use App\Widget\TechnicalReport;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What was already reported from the page of the site the widget is
 * shown on: the issues whose report names that page, for whoever linked
 * their account, each as far as they may see it. They are read here and
 * opened in Cairn: nothing is changed from the widget. The page is what
 * the site says it is, data like the rest: it only chooses among what
 * the viewer sees of the project.
 */
#[Route('/widget/{workspaceKey}/{projectKey}/issues', requirements: ['workspaceKey' => Workspace::KEY_FORMAT, 'projectKey' => Project::KEY_FORMAT])]
#[IsGranted('view', subject: 'project')]
final class PageIssuesController extends AbstractController
{
    /** How many issues of a page the panel lists: past that, the project is where to read them. */
    private const int LISTED = 50;
    /** How long a closed issue stays in the list: past that, it says nothing of the page as it is. */
    private const string CLOSED_FOR = '-6 months';

    public function __construct(
        private readonly QueryBus $queries,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The issues of the page, in the `widget-report` Turbo frame of the panel: those still open, then, folded, those closed in the last six months.
     */
    #[Route('', name: 'app_widget_issues', methods: ['GET'])]
    public function list(#[CurrentProject] Project $project, #[CurrentUser] User $viewer, Request $request): Response
    {
        return $this->render('widget/issues.html.twig', [
            'project' => $project,
            'open' => $this->issues($project, $viewer, $request, self::LISTED),
            'closed' => $this->issues($project, $viewer, $request, self::LISTED, [PlaceStatus::Closed]),
        ]);
    }

    /**
     * How many issues of the page are still open, and the sentence that says so: what the button of the site carries.
     */
    #[Route('/count', name: 'app_widget_issues_count', methods: ['GET'])]
    public function count(#[CurrentProject] Project $project, #[CurrentUser] User $viewer, Request $request): JsonResponse
    {
        $count = $this->issues($project, $viewer, $request, 1)->total;

        return $this->json(['count' => $count, 'label' => $this->translator->trans('widget.issues.count', ['%count%' => $count])]);
    }

    /**
     * @param list<PlaceStatus> $status
     *
     * @return Pagination<Issue>
     */
    private function issues(Project $project, User $viewer, Request $request, int $perPage, array $status = []): Pagination
    {
        // an address that names no page of the web is the page of no issue
        if (null === $page = TechnicalReport::address($request->query->getString('page'))) {
            return new Pagination([], 0, 1, $perPage);
        }

        return $this->queries->ask(new SearchIssues($viewer, projectId: (int) $project->getId(), status: $status, perPage: $perPage, reportedFrom: $page, closedSince: $this->clock->now()->modify(self::CLOSED_FOR)));
    }
}
