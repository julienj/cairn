<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Webhook;

use App\Entity\Webhook;
use App\Message\Command\Webhook\AddWebhook;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\ProjectRepository;
use App\Security\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class AddWebhookHandler
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly WebhookSupport $support,
        private readonly ProjectActor $actor,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AddWebhook $command): Webhook
    {
        $project = $this->projects->find($command->projectId) ?? throw WebhookException::notFound('Project', $command->projectId);
        $this->actor->denyUnlessGranted($command->actorId, Permission::WebhookManage, $project);
        $this->support->checkUrl($command->url);
        $events = $this->support->events($command->events);

        $webhook = new Webhook($project, $command->url, $events, $this->support->tracker($project, $command->trackerId), Webhook::newSecret());
        $this->entityManager->persist($webhook);

        return $webhook;
    }
}
