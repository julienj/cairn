<?php

declare(strict_types=1);

namespace App\Forge\Event;

use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * A forge delivered a successful deployment of a linked repository,
 * authenticated against that link: the event is bound to it, and through
 * it to one project. It names the commit now deployed, not the issues:
 * those are what lies between this commit and the previous deployment of
 * the environment (RecordDeploymentHandler).
 */
final class DeploymentReceived extends RemoteEvent
{
    public function __construct(
        string $id,
        public readonly int $codeRepositoryId,
        public readonly string $environment,
        public readonly string $sha,
        public readonly string $url,
    ) {
        parent::__construct('deployment', $id, []);
    }
}
