<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ErrorTracker;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ErrorTracker>
 */
class ErrorTrackerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ErrorTracker::class);
    }

    /**
     * @return list<ErrorTracker>
     */
    public function findByProject(Project $project): array
    {
        return $this->findBy(['project' => $project], ['origin' => 'ASC']);
    }

    /**
     * The tracker of that origin, given as ErrorTracker::originOf() writes it.
     */
    public function findOneByOrigin(Project $project, string $origin): ?ErrorTracker
    {
        return $this->findOneBy(['project' => $project, 'origin' => $origin]);
    }
}
