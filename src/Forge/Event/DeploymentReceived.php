<?php

declare(strict_types=1);

namespace App\Forge\Event;

use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * A CI reported a deployment of a linked repository, authenticated against
 * that link and bound to it as PushReceived is. It names the commits
 * shipped by their messages: the issues are those whose keys they mention.
 */
final class DeploymentReceived extends RemoteEvent
{
    public function __construct(
        string $id,
        public readonly int $codeRepositoryId,
        public readonly string $environment,
        public readonly string $sha,
        public readonly string $url,
        public readonly string $commits,
    ) {
        parent::__construct('deployment', $id, []);
    }
}
