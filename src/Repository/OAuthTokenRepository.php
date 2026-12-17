<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OAuthToken;
use App\OAuth\OpaqueSecret;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthToken>
 */
class OAuthTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthToken::class);
    }

    /**
     * The pair an access token is of, with its authorization, its user
     * and its application.
     */
    public function findOneByAccess(#[\SensitiveParameter] string $secret): ?OAuthToken
    {
        return $this->findOneWith('accessHash', $secret);
    }

    public function findOneByRefresh(#[\SensitiveParameter] string $secret): ?OAuthToken
    {
        return $this->findOneWith('refreshHash', $secret);
    }

    private function findOneWith(string $column, #[\SensitiveParameter] string $secret): ?OAuthToken
    {
        /** @var ?OAuthToken $token */
        $token = $this->createQueryBuilder('t')
            ->addSelect('g', 'u', 'c')
            ->join('t.grant', 'g')
            ->join('g.user', 'u')
            ->join('g.client', 'c')
            ->where(\sprintf('t.%s = :hash', $column))
            ->setParameter('hash', OpaqueSecret::hash($secret))
            ->getQuery()
            ->getOneOrNullResult();

        return $token;
    }

    /**
     * Retires the pair, in one statement: of two refreshes that arrive
     * together only one is told it did.
     */
    public function rotate(OAuthToken $token, \DateTimeImmutable $at): bool
    {
        return 1 === $this->getEntityManager()->createQueryBuilder()
            ->update(OAuthToken::class, 't')
            ->set('t.rotatedAt', ':at')
            ->where('t.id = :id')
            ->andWhere('t.rotatedAt IS NULL')
            ->setParameter('at', $at, 'datetime_immutable')
            ->setParameter('id', $token->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Removes the pairs whose refresh token nobody can use any more.
     */
    public function removeExpired(\DateTimeImmutable $now): int
    {
        return (int) $this->getEntityManager()->createQuery(\sprintf('DELETE FROM %s t WHERE t.refreshExpiresAt <= :now', OAuthToken::class))
            ->setParameter('now', $now, 'datetime_immutable')
            ->execute();
    }
}
