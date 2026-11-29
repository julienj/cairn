<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Message\Query\Project\ListVisibleProjects;
use App\Message\Query\Project\ProjectSummary;
use App\Message\QueryBus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Every project the signed-in user may open, grouped by workspace: those
 * that are worked on, and at an address of their own those that are
 * read-only, archived or of an archived workspace. A workspace is only a
 * grouping here: it is managed in the administration. The page narrows
 * the list as one types, in the browser: all of it is there.
 */
final class ProjectsController extends AbstractController
{
    #[Route('/projects', name: 'app_projects', methods: ['GET'])]
    public function active(#[CurrentUser] User $viewer, QueryBus $queries): Response
    {
        return $this->projects($viewer, $queries, archived: false);
    }

    #[Route('/projects/archived', name: 'app_projects_archived', methods: ['GET'])]
    public function archived(#[CurrentUser] User $viewer, QueryBus $queries): Response
    {
        return $this->projects($viewer, $queries, archived: true);
    }

    private function projects(User $viewer, QueryBus $queries, bool $archived): Response
    {
        $active = $readOnly = [];
        foreach ($queries->ask(new ListVisibleProjects($viewer)) as $summary) {
            if ($summary->project->isReadOnly()) {
                $readOnly[] = $summary;
            } else {
                $active[] = $summary;
            }
        }

        return $this->render('projects.html.twig', [
            'groups' => ProjectSummary::byWorkspace($archived ? $readOnly : $active),
            'archived' => $archived,
            'counts' => ['active' => \count($active), 'archived' => \count($readOnly)],
        ]);
    }
}
