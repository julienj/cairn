<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Webhook;
use App\Entity\WebhookDelivery;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WebhookDelivery>
 */
class WebhookDeliveryRepository extends ServiceEntityRepository
{
    /** How many attempts a webhook keeps. */
    public const int KEPT = 50;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WebhookDelivery::class);
    }

    /**
     * The latest attempts of a webhook, the last first.
     *
     * @return list<WebhookDelivery>
     */
    public function findLatest(Webhook $webhook, int $limit = self::KEPT): array
    {
        return $this->findBy(['webhook' => $webhook], ['id' => 'DESC'], $limit);
    }

    /**
     * Forgets the attempts of a webhook beyond the latest ones.
     */
    public function prune(Webhook $webhook): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM webhook_delivery WHERE webhook_id = :webhook AND id NOT IN (SELECT id FROM webhook_delivery WHERE webhook_id = :webhook ORDER BY id DESC LIMIT '.self::KEPT.')',
            ['webhook' => $webhook->getId()],
        );
    }
}
