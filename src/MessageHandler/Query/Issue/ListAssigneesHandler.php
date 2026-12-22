<?php

declare(strict_types=1);

namespace App\MessageHandler\Query\Issue;

use App\Entity\Comment;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Entity\User;
use App\Message\Query\Issue\ListAssignees;
use App\Message\Query\Issue\ListSubscribers;
use App\Message\Query\Project\ListProjectMembers;
use App\Message\QueryBus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Who may be assigned is ListProjectMembers, only reordered. What an
 * external viewer may not read does not move anyone up: the order would
 * tell who wrote it.
 */
#[AsMessageHandler(bus: 'query.bus')]
final class ListAssigneesHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly QueryBus $queries,
    ) {
    }

    /**
     * @return list<User>
     */
    public function __invoke(ListAssignees $query): array
    {
        $issue = $query->issue;
        $publicOnly = !$query->viewer->isInternal();

        // The closest tie is written last, so that it wins.
        $ranks = [];
        foreach ($this->queries->ask(new ListSubscribers($issue)) as $subscriber) {
            $ranks[(int) $subscriber->getId()] = 2;
        }
        foreach ([Comment::class, JournalEntry::class] as $class) {
            foreach ($this->authorIds($class, $issue, $publicOnly) as $id) {
                $ranks[$id] = 1;
            }
        }
        if (null !== $issue->getAuthor()) {
            $ranks[(int) $issue->getAuthor()->getId()] = 0;
        }

        $members = $this->queries->ask(new ListProjectMembers($issue->getProject()));
        // The sort is stable: each rank keeps the order by name.
        usort($members, static fn (User $a, User $b): int => ($ranks[(int) $a->getId()] ?? 3) <=> ($ranks[(int) $b->getId()] ?? 3));

        return $members;
    }

    /**
     * @param class-string<Comment|JournalEntry> $class
     *
     * @return list<int>
     */
    private function authorIds(string $class, Issue $issue, bool $publicOnly): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT IDENTITY(e.author)')
            ->from($class, 'e')
            ->where('e.issue = :issue')
            ->andWhere('e.author IS NOT NULL')
            ->setParameter('issue', $issue);
        if ($publicOnly) {
            $queryBuilder->andWhere('e.private = false');
        }

        return array_values(array_map(intval(...), $queryBuilder->getQuery()->getSingleColumnResult()));
    }
}
