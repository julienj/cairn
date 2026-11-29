<?php

declare(strict_types=1);

namespace App\Controller\Project;

use App\Entity\Project;
use App\Entity\Workspace;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Who holds which role on a project, people and teams, role by role:
 * what its manager grants, changes and takes back there, and the
 * referent of each role (Access:Project).
 */
final class AccessController extends AbstractController
{
    #[Route(
        '/{workspaceKey}/{projectKey}/access',
        name: 'app_project_access',
        requirements: ['workspaceKey' => Workspace::KEY_FORMAT, 'projectKey' => Project::KEY_FORMAT],
        methods: ['GET'],
    )]
    #[IsGranted('project.manage_members', subject: 'project')]
    public function __invoke(#[CurrentProject] Project $project, Request $request): Response
    {
        // `?add=1` opens the page with the dialog inviting someone
        return $this->render('project/access.html.twig', ['project' => $project, 'adding' => $request->query->getBoolean('add')]);
    }
}
