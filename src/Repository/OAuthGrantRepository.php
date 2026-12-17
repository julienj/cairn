<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\OAuthToken;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthGrant>
 */
class OAuthGrantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthGrant::class);
    }

    /**
     * What a user authorized, with the application of each, the latest first.
     *
     * @return list<OAuthGrant>
     */
    public function findByUser(User $user): array
    {
        /** @var list<OAuthGrant> $grants */
        $grants = $this->createQueryBuilder('g')
            ->addSelect('c')
            ->join('g.client', 'c')
            ->where('g.user = :user')
            ->setParameter('user', $user)
            ->orderBy('g.createdAt', 'DESC')
            ->addOrderBy('g.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $grants;
    }

    /**
     * How many authorizations each application holds.
     *
     * @return array<int, int> by the id of the application
     */
    public function countByClient(): array
    {
        /** @var list<array{client: int, total: int}> $rows */
        $rows = $this->createQueryBuilder('g')
            ->select('IDENTITY(g.client) AS client', 'COUNT(g.id) AS total')
            ->groupBy('g.client')
            ->getQuery()
            ->getArrayResult();

        return array_map(intval(...), array_column($rows, 'total', 'client'));
    }

    public function countOfClient(OAuthClient $client): int
    {
        return $this->count(['client' => $client]);
    }

    /**
     * Ends an authorization in one statement, its tokens with it (the
     * database removes them): what a refusal of the token endpoint must
     * leave done.
     */
    public function end(OAuthGrant $grant): void
    {
        $this->getEntityManager()->createQuery(\sprintf('DELETE FROM %s g WHERE g.id = :id', OAuthGrant::class))
            ->execute(['id' => $grant->getId()]);
    }

    /**
     * Ends everything a user authorized: their account opens the API no more.
     */
    public function removeOfUser(User $user): void
    {
        $this->getEntityManager()->createQuery(\sprintf('DELETE FROM %s g WHERE g.user = :user', OAuthGrant::class))
            ->execute(['user' => $user->getId()]);
    }

    public function markUsed(OAuthGrant $grant, \DateTimeImmutable $at): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(OAuthGrant::class, 'g')
            ->set('g.lastUsedAt', ':at')
            ->where('g.id = :id')
            ->setParameter('at', $at, 'datetime_immutable')
            ->setParameter('id', $grant->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Removes the authorizations that have no token left: their last
     * refresh token expired without being used.
     */
    public function removeWithoutToken(\DateTimeImmutable $before): int
    {
        return (int) $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s g WHERE g.createdAt < :before AND NOT EXISTS (SELECT 1 FROM %s t WHERE t.grant = g)',
            OAuthGrant::class,
            OAuthToken::class,
        ))
            ->setParameter('before', $before, 'datetime_immutable')
            ->execute();
    }
}
