<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Attachment;
use App\Entity\AutomationRun;
use App\Entity\Comment;
use App\Entity\ErrorReference;
use App\Entity\Import;
use App\Entity\Issue;
use App\Entity\IssueLink;
use App\Entity\JournalEntry;
use App\Entity\PendingNotification;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Sign-in lookup: emails are stored lowercase, whatever the user types.
     */
    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->findOneBy(['email' => mb_strtolower(trim($identifier))]);
    }

    /**
     * Ties an account to what the identity provider calls it, at its first
     * sign-in through it. Written here and nowhere else: authentication is
     * not a command. An account already bound is left as it is.
     */
    public function bindSubject(User $user, string $subject): void
    {
        $user->bindSubject($subject);

        $this->getEntityManager()->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.oidcSubject', ':subject')
            ->where('u.id = :id')
            ->andWhere('u.oidcSubject IS NULL')
            ->setParameter('subject', $subject)
            ->setParameter('id', $user->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * The accounts that may be given a role, by name.
     *
     * @return list<User>
     */
    public function findActive(): array
    {
        return $this->findBy(['active' => true], ['lastName' => 'ASC', 'firstName' => 'ASC']);
    }

    /**
     * The companies already typed on an account, for the suggestions of
     * the form: distinct, by name.
     *
     * @return list<string>
     */
    public function findCompanies(): array
    {
        /** @var list<array{company: string}> $rows */
        $rows = $this->createQueryBuilder('u')
            ->select('DISTINCT u.company AS company')
            ->andWhere('u.company IS NOT NULL')
            ->orderBy('u.company')
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'company');
    }

    /**
     * Whether the account left a trace that must keep its name: an issue
     * it wrote or holds, a comment, a line of history, a file attached, a
     * link, an import, something that triggered a rule. Such an account is
     * deactivated, never deleted (DeleteUser).
     */
    public function hasHistory(User $user): bool
    {
        $traces = [
            [Issue::class, 'author'],
            [Issue::class, 'assignee'],
            [Comment::class, 'author'],
            [JournalEntry::class, 'author'],
            [IssueLink::class, 'createdBy'],
            [ErrorReference::class, 'createdBy'],
            [Import::class, 'createdBy'],
            [AutomationRun::class, 'actor'],
            [PendingNotification::class, 'actor'],
        ];
        foreach ($traces as [$class, $property]) {
            if ($this->getEntityManager()->getRepository($class)->count([$property => $user]) > 0) {
                return true;
            }
        }
        $attached = $this->getEntityManager()->createQuery(\sprintf('SELECT COUNT(a.id) FROM %s a WHERE a.uploadedBy = :user AND a.issue IS NOT NULL', Attachment::class))
            ->setParameter('user', $user)
            ->getSingleScalarResult();

        return $attached > 0;
    }

    /**
     * Who may still administer the instance: at least one must remain.
     */
    public function countActiveAdministrators(): int
    {
        return $this->count(['admin' => true, 'active' => true]);
    }
}
