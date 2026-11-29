<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\ProjectReferent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProjectReferent>
 */
class ProjectReferentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectReferent::class);
    }

    /**
     * The memberships a project names as referents, its own or those of
     * its workspace, with their holders.
     *
     * @return list<ProjectReferent>
     */
    public function findOn(Project $project): array
    {
        /* @var list<ProjectReferent> */
        return $this->createQueryBuilder('r')
            ->addSelect('m', 'u')
            ->join('r.membership', 'm')
            ->join('m.user', 'u')
            ->where('r.project = :project')
            ->setParameter('project', $project)
            ->orderBy('r.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * A membership whose role changes answers for the former one nowhere.
     */
    public function forget(Membership $membership): void
    {
        $this->createQueryBuilder('r')
            ->delete()
            ->where('r.membership = :membership')
            ->setParameter('membership', $membership)
            ->getQuery()
            ->execute();
    }
}
