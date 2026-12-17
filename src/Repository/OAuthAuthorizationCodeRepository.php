<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OAuthAuthorizationCode;
use App\OAuth\OpaqueSecret;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthAuthorizationCode>
 */
class OAuthAuthorizationCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthAuthorizationCode::class);
    }

    public function findOneBySecret(#[\SensitiveParameter] string $secret): ?OAuthAuthorizationCode
    {
        return $this->findOneBy(['hash' => OpaqueSecret::hash($secret)]);
    }

    /**
     * Takes the code, in one statement: of two exchanges that arrive
     * together only one is told it did.
     */
    public function consume(OAuthAuthorizationCode $code, \DateTimeImmutable $at): bool
    {
        return 1 === $this->getEntityManager()->createQueryBuilder()
            ->update(OAuthAuthorizationCode::class, 'c')
            ->set('c.consumedAt', ':at')
            ->where('c.id = :id')
            ->andWhere('c.consumedAt IS NULL')
            ->setParameter('at', $at, 'datetime_immutable')
            ->setParameter('id', $code->getId())
            ->getQuery()
            ->execute();
    }

    public function removeExpired(\DateTimeImmutable $before): int
    {
        return (int) $this->getEntityManager()->createQuery(\sprintf('DELETE FROM %s c WHERE c.expiresAt <= :before', OAuthAuthorizationCode::class))
            ->setParameter('before', $before, 'datetime_immutable')
            ->execute();
    }
}
