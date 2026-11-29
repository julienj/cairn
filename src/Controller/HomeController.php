<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Enum\Criticality;
use App\Entity\Enum\PlaceStatus;
use App\Entity\User;
use App\Message\Query\Issue\SearchIssues;
use App\Message\Query\Project\ListVisibleProjects;
use App\Message\QueryBus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Landing page after sign-in, across every project, in the order of what
 * one does on arriving: what to look at first (the issues assigned to
 * the viewer that are blocking, then those that wait, a blocking one
 * being told once), the first of their
 * issues, assigned and created, each leading to its full list, then the
 * projects that moved last.
 */
final class HomeController extends AbstractController
{
    private const int PROJECTS = 6;

    /** How many issues each reason to look at one first shows, at most. */
    private const int SIGNALS = 10;

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function __invoke(#[CurrentUser] User $viewer, QueryBus $queries, ClockInterface $clock): Response
    {
        return $this->render('home.html.twig', [
            'today' => $clock->now(),
            'projects' => $queries->ask(new ListVisibleProjects($viewer, recent: self::PROJECTS)),
            'waiting' => $queries->ask(new SearchIssues($viewer, assigneeId: $viewer->getId(), status: [PlaceStatus::Waiting], criticality: self::notBlocking(), perPage: self::SIGNALS)),
            'blocking' => $queries->ask(new SearchIssues($viewer, assigneeId: $viewer->getId(), criticality: [Criticality::Blocking], perPage: self::SIGNALS)),
            'assigned' => $queries->ask(new SearchIssues($viewer, assigneeId: $viewer->getId())),
            'created' => $queries->ask(new SearchIssues($viewer, authorId: $viewer->getId())),
        ]);
    }

    /**
     * Every criticality but the one that has a panel of its own.
     *
     * @return list<Criticality>
     */
    private static function notBlocking(): array
    {
        return array_values(array_filter(Criticality::cases(), static fn (Criticality $criticality): bool => Criticality::Blocking !== $criticality));
    }
}
