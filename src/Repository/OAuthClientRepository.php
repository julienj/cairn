<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Enum\OAuthClientOrigin;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthClient>
 */
class OAuthClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthClient::class);
    }

    public function findOneByIdentifier(string $identifier): ?OAuthClient
    {
        return $this->findOneBy(['identifier' => $identifier]);
    }

    /**
     * Every application, those an administrator declared first, then by name.
     *
     * @return list<OAuthClient>
     */
    public function findAllOrdered(): array
    {
        /** @var list<OAuthClient> $clients */
        $clients = $this->createQueryBuilder('c')
            ->addSelect("CASE WHEN c.origin = 'admin' THEN 0 ELSE 1 END AS HIDDEN declared")
            ->orderBy('declared', 'ASC')
            ->addOrderBy('LOWER(c.name)', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $clients;
    }

    /**
     * Notes that the application was used, without loading nor flushing
     * anything else: authenticating is not a command.
     */
    public function markUsed(OAuthClient $client, \DateTimeImmutable $at): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(OAuthClient::class, 'c')
            ->set('c.lastUsedAt', ':at')
            ->where('c.id = :id')
            ->setParameter('at', $at, 'datetime_immutable')
            ->setParameter('id', $client->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Removes the applications nobody vouched for and nobody uses: created
     * before the date, and holding no authorization.
     */
    public function removeUnused(\DateTimeImmutable $before): int
    {
        return (int) $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s c WHERE c.origin <> :admin AND c.createdAt < :before AND NOT EXISTS (SELECT 1 FROM %s g WHERE g.client = c)',
            OAuthClient::class,
            OAuthGrant::class,
        ))
            ->setParameter('admin', OAuthClientOrigin::Admin)
            ->setParameter('before', $before, 'datetime_immutable')
            ->execute();
    }
}
