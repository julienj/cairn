<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ErrorReference;
use App\Entity\Issue;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ErrorReference>
 */
class ErrorReferenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ErrorReference::class);
    }

    public function findOne(Issue $issue, string $url): ?ErrorReference
    {
        return $this->findOneBy(['issue' => $issue, 'url' => $url]);
    }
}
