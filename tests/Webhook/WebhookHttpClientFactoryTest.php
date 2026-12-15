<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use App\Webhook\WebhookHttpClientFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * What a webhook may reach: the web, not the network behind the server,
 * unless the instance names the part of it it allows.
 */
final class WebhookHttpClientFactoryTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function privateAddresses(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/hook'];
        yield 'the network of the machine' => ['http://10.0.0.5/hook'];
        yield 'a local network' => ['http://192.168.1.20:8080/hook'];
        yield 'the metadata of a cloud' => ['http://169.254.169.254/latest/meta-data'];
        yield 'loopback in IPv6' => ['http://[::1]/hook'];
    }

    #[DataProvider('privateAddresses')]
    public function testAPrivateAddressIsRefusedByDefault(string $url): void
    {
        $client = WebhookHttpClientFactory::create(new MockHttpClient(new MockResponse('ok')), '');

        $this->expectException(TransportExceptionInterface::class);
        $client->request('POST', $url)->getStatusCode();
    }

    public function testTheNetworksTheInstanceAllowsAreReached(): void
    {
        $client = WebhookHttpClientFactory::create(new MockHttpClient(static fn (): MockResponse => new MockResponse('ok')), ' 10.0.0.5 , 192.168.1.0/24,');

        self::assertSame(200, $client->request('POST', 'http://10.0.0.5/hook')->getStatusCode());
        self::assertSame(200, $client->request('POST', 'http://192.168.1.20/hook')->getStatusCode());
        $this->expectException(TransportExceptionInterface::class);
        $client->request('POST', 'http://10.0.0.6/hook')->getStatusCode();
    }
}
