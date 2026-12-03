<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CodeRepository;
use App\Entity\Project;
use App\Entity\RepositoryEnvironment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RepositoryEnvironment>
 */
class RepositoryEnvironmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RepositoryEnvironment::class);
    }

    public function findOne(CodeRepository $repository, string $name): ?RepositoryEnvironment
    {
        return $this->findOneBy(['codeRepository' => $repository, 'name' => $name]);
    }

    /**
     * The environments the deployments of a project's linked repositories
     * were seen to go to.
     *
     * @return list<string>
     */
    public function findNamesByProject(Project $project): array
    {
        return array_column($this->createQueryBuilder('e')
            ->select('DISTINCT e.name')
            ->join('e.codeRepository', 'r')
            ->where('r.project = :project')
            ->setParameter('project', $project)
            ->getQuery()->getScalarResult(), 'name');
    }
}
