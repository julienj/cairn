<?php

declare(strict_types=1);

namespace App\Webhook;

use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Puts a client behind the guard against the private networks: a webhook
 * is an address typed by a manager, and must not reach what the server
 * reaches and the manager does not (the metadata of the cloud, the
 * database). The networks the instance allows anyway are the environment's.
 */
final class WebhookHttpClientFactory
{
    /**
     * @param string $allowed IPs or subnets in CIDR notation, separated by commas
     */
    public static function create(HttpClientInterface $client, string $allowed): NoPrivateNetworkHttpClient
    {
        $allowList = array_values(array_filter(array_map(trim(...), explode(',', $allowed)), static fn (string $network): bool => '' !== $network));

        return new NoPrivateNetworkHttpClient($client, null, $allowList);
    }
}
