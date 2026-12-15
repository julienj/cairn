<?php

declare(strict_types=1);

namespace App\Forge;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where a CI reports its deployments, whatever the forge: absolute, built
 * from `DEFAULT_URI` as the delivery URL of a forge is, since it is pasted
 * in a CI configuration and not followed by the browser.
 */
final readonly class DeploymentWebhook
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $defaultUri,
    ) {
    }

    public function url(): string
    {
        return rtrim($this->defaultUri, '/').$this->urlGenerator->generate('_webhook_controller', ['type' => 'deployment']);
    }
}
