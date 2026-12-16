<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Webhook;

use App\Entity\Enum\DeliveryOutcome;
use App\Entity\Enum\WebhookEvent;
use App\Entity\Webhook;
use App\Entity\WebhookDelivery;
use App\Message\Command\Webhook\AddWebhook;
use App\Message\Command\Webhook\RemoveWebhook;
use App\Message\Command\Webhook\UpdateWebhook;
use App\Message\CommandBus;
use App\Message\Webhook\DeliverWebhook;
use App\MessageHandler\Webhook\DeliverWebhookHandler;
use App\Repository\WebhookDeliveryRepository;
use App\Tests\KernelHelpers;
use App\Tests\MessageHandler\Command\Issue\IssueFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Webhook\StandardWebhooksSignature;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The call to the address of a webhook, as the worker makes it: what the
 * receiver is sent and how it checks it, what is kept of each attempt, and
 * when one is made again. Nothing leaves the machine: the client of the
 * webhooks is a mock in the test environment.
 */
final class DeliverWebhookHandlerTest extends KernelTestCase
{
    use KernelHelpers;

    private CommandBus $commands;
    private EntityManagerInterface $entityManager;
    private IssueFixtures $fixtures;
    private MockHttpClient $client;
    private DeliverWebhookHandler $handler;

    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    private array $requests = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->fixtures = new IssueFixtures($this->entityManager, $this->commands);
        $client = self::getContainer()->get('app.webhook.http_client');
        self::assertInstanceOf(MockHttpClient::class, $client);
        $this->client = $client;
        $this->handler = self::getContainer()->get(DeliverWebhookHandler::class);
        $this->answer(200);
    }

    public function testTheReceiverIsSentASignedSummaryItCanCheck(): void
    {
        $webhook = $this->webhook();

        ($this->handler)($this->message($webhook));

        self::assertCount(1, $this->requests);
        ['url' => $url, 'headers' => $headers, 'body' => $body] = $this->requests[0];
        self::assertSame('https://hooks.example.com/cairn', $url);
        self::assertSame('application/json', $headers['content-type']);
        self::assertSame('delivery-1', $headers['webhook-id']);
        self::assertArrayNotHasKey('webhook-event', $headers, 'the name of the event is in the signed body');
        self::assertSame(
            StandardWebhooksSignature::sign('delivery-1', $headers['webhook-timestamp'], $body, $webhook->getSecret()),
            $headers['webhook-signature'],
        );
        self::assertSame(['type' => 'issue.place_changed', 'data' => ['issue' => ['key' => 'MD-SPT-1']]], json_decode($body, true, flags: \JSON_THROW_ON_ERROR));

        $delivery = $this->deliveries($webhook)[0];
        self::assertSame([DeliveryOutcome::Delivered, 1, null, null, 'delivery-1', WebhookEvent::PlaceChanged, 'MD-SPT-1'], [$delivery->getOutcome(), $delivery->getAttempt(), $delivery->getStatusCode(), $delivery->getError(), $delivery->getDeliveryId(), $delivery->getEvent(), $delivery->getIssueKey()]);
        self::assertSame([], $this->retries());
    }

    public function testARefusalIsCalledAgainLaterWithTheSameIdentity(): void
    {
        $webhook = $this->webhook();
        $this->answer(500);

        ($this->handler)($this->message($webhook));

        $delivery = $this->deliveries($webhook)[0];
        self::assertSame([DeliveryOutcome::Retrying, 500, 'HTTP 500'], [$delivery->getOutcome(), $delivery->getStatusCode(), $delivery->getError()]);
        $retries = $this->retries();
        self::assertCount(1, $retries);
        [$message, $delay] = $retries[0];
        self::assertSame([2, 'delivery-1'], [$message->attempt, $message->deliveryId], 'a repeat the receiver can tell by its id');
        self::assertSame(60_000, $delay);
    }

    public function testTheWaitGrowsAndTheLastAttemptOnlySaysItFailed(): void
    {
        $webhook = $this->webhook();
        $this->answer(404);

        $delays = [];
        $message = $this->message($webhook);
        while (!$message->isLast()) {
            ($this->handler)($message);
            [[$message, $delay]] = $this->retries(reset: true);
            $delays[] = $delay;
        }
        self::assertSame([60_000, 300_000, 1_800_000, 7_200_000, 21_600_000], $delays);

        ($this->handler)($message);

        self::assertSame([], $this->retries(), 'nothing is queued after the last attempt, and nothing reaches the failed transport');
        $outcomes = array_map(static fn (WebhookDelivery $delivery): DeliveryOutcome => $delivery->getOutcome(), array_reverse($this->deliveries($webhook)));
        self::assertSame([...array_fill(0, 5, DeliveryOutcome::Retrying), DeliveryOutcome::Failed], $outcomes);
    }

    public function testAnAddressThatDoesNotAnswerIsReportedAsSuch(): void
    {
        $webhook = $this->webhook();
        $this->client->setResponseFactory(static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));

        ($this->handler)($this->message($webhook));

        $delivery = $this->deliveries($webhook)[0];
        self::assertSame(DeliveryOutcome::Retrying, $delivery->getOutcome());
        self::assertNull($delivery->getStatusCode());
        self::assertStringContainsString('Connection refused', (string) $delivery->getError());
    }

    public function testATestIsNeverCalledAgain(): void
    {
        $webhook = $this->webhook();
        $this->answer(500);

        ($this->handler)(new DeliverWebhook((int) $webhook->getId(), 'ping-1', WebhookEvent::Ping, null, ['type' => 'ping', 'data' => []], maxAttempts: 1));

        self::assertSame(DeliveryOutcome::Failed, $this->deliveries($webhook)[0]->getOutcome());
        self::assertSame([], $this->retries());
    }

    public function testASwitchedOffOrRemovedWebhookIsNotCalledBeyondATest(): void
    {
        $webhook = $this->webhook();
        $this->commands->dispatch(new UpdateWebhook((int) $this->fixtures->manager->getId(), (int) $webhook->getId(), active: false));

        ($this->handler)($this->message($webhook));
        self::assertSame([], $this->requests, 'the attempts that were queued when it was switched off are dropped');

        ($this->handler)(new DeliverWebhook((int) $webhook->getId(), 'ping-1', WebhookEvent::Ping, null, ['type' => 'ping', 'data' => []], maxAttempts: 1));
        self::assertCount(1, $this->requests, 'a test goes to a webhook that is switched off');

        $message = $this->message($webhook);
        $this->commands->dispatch(new RemoveWebhook((int) $this->fixtures->manager->getId(), (int) $webhook->getId()));
        ($this->handler)($message);
        self::assertCount(1, $this->requests);
    }

    public function testOnlyTheLatestAttemptsOfAWebhookAreKept(): void
    {
        $webhook = $this->webhook();
        $other = $this->webhook('https://hooks.example.com/other');

        for ($i = 0; $i < WebhookDeliveryRepository::KEPT + 3; ++$i) {
            ($this->handler)(new DeliverWebhook((int) $webhook->getId(), 'delivery-'.$i, WebhookEvent::PlaceChanged, 'MD-SPT-1', ['type' => 'issue.place_changed']));
        }
        ($this->handler)($this->message($other));

        $kept = $this->deliveries($webhook);
        self::assertCount(WebhookDeliveryRepository::KEPT, $kept);
        self::assertSame('delivery-'.(WebhookDeliveryRepository::KEPT + 2), $kept[0]->getDeliveryId());
        self::assertCount(1, $this->deliveries($other), 'the history of another webhook is not touched');
    }

    private function webhook(string $url = 'https://hooks.example.com/cairn'): Webhook
    {
        return $this->commands->dispatch(new AddWebhook((int) $this->fixtures->manager->getId(), (int) $this->fixtures->access->shop->getId(), $url, [WebhookEvent::PlaceChanged]));
    }

    private function message(Webhook $webhook): DeliverWebhook
    {
        return new DeliverWebhook((int) $webhook->getId(), 'delivery-1', WebhookEvent::PlaceChanged, 'MD-SPT-1', ['type' => 'issue.place_changed', 'data' => ['issue' => ['key' => 'MD-SPT-1']]]);
    }

    private function answer(int $status): void
    {
        $this->requests = [];
        $this->client->setResponseFactory(function (string $method, string $url, array $options) use ($status): ResponseInterface {
            $headers = [];
            foreach ($options['headers'] as $header) {
                [$name, $value] = explode(': ', $header, 2);
                $headers[strtolower($name)] = $value;
            }
            $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $options['body']];

            return new MockResponse('', ['http_code' => $status]);
        });
    }

    /**
     * @return list<WebhookDelivery>
     */
    private function deliveries(Webhook $webhook): array
    {
        $this->entityManager->clear();

        return self::getContainer()->get(WebhookDeliveryRepository::class)->findLatest($webhook);
    }

    /**
     * What the handler sent itself to be called again, with its delay in milliseconds.
     *
     * @return list<array{DeliverWebhook, int}>
     */
    private function retries(bool $reset = false): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $retries = [];
        foreach ($async->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof DeliverWebhook && $message->attempt > 1) {
                $retries[] = [$message, $envelope->last(DelayStamp::class)?->getDelay() ?? 0];
            }
        }
        if ($reset) {
            $async->reset();
        }

        return $retries;
    }
}
