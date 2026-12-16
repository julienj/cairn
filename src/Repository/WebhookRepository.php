<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Project;
use App\Entity\Webhook;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Webhook>
 */
class WebhookRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Webhook::class);
    }

    /**
     * The webhooks of a project, in the order they were declared.
     *
     * @return list<Webhook>
     */
    public function findByProject(Project $project): array
    {
        return $this->findBy(['project' => $project], ['id' => 'ASC']);
    }

    /**
     * @return list<Webhook>
     */
    public function findActive(Project $project): array
    {
        return $this->findBy(['project' => $project, 'active' => true], ['id' => 'ASC']);
    }
}
