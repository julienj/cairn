<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Comment;
use App\Entity\Enum\Forge;
use App\Entity\Enum\JournalEntryType;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<JournalEntry>
 */
class JournalEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, JournalEntry::class);
    }

    /**
     * The entries a comment came with (an action commented at once).
     *
     * @return list<JournalEntry>
     */
    public function findByComment(Comment $comment): array
    {
        return $this->findBy(['comment' => $comment]);
    }

    /** Whether this deployment of this commit is already journaled on the issue. */
    public function hasDeployed(Issue $issue, Forge $forge, string $repository, string $environment, string $sha): bool
    {
        $entries = $this->findBy(['issue' => $issue, 'type' => JournalEntryType::Deployed]);

        return array_any($entries, static fn (JournalEntry $entry): bool => $entry->text('forge') === $forge->value
            && $entry->text('repository') === $repository
            && $entry->text('environment') === $environment
            && $entry->text('sha') === substr($sha, 0, 8));
    }

    /**
     * The entries that changed the place of the issue, oldest first.
     * Privacy is not applied: a place is never private, only the comment
     * that came with a transition may be.
     *
     * @return list<JournalEntry>
     */
    public function findPlaceChanges(Issue $issue): array
    {
        /* @var list<JournalEntry> */
        return $this->createQueryBuilder('e')
            ->andWhere('e.issue = :issue')
            ->andWhere('e.type IN (:types)')
            ->setParameter('issue', $issue)
            ->setParameter('types', [JournalEntryType::Transitioned->value, JournalEntryType::TrackerChanged->value, JournalEntryType::Moved->value])
            ->orderBy('e.at', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The last entry written by an internal user whose account is
     * still active.
     */
    public function findLastByInternal(Issue $issue): ?JournalEntry
    {
        /* @var JournalEntry|null */
        return $this->createQueryBuilder('e')
            ->join('e.author', 'u')
            ->andWhere('e.issue = :issue')
            ->andWhere('u.internal = true')
            ->andWhere('u.active = true')
            ->setParameter('issue', $issue)
            ->orderBy('e.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
