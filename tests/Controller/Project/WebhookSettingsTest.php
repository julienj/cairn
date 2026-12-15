<?php

declare(strict_types=1);

namespace App\Tests\Controller\Project;

use App\Entity\Enum\DeliveryOutcome;
use App\Entity\Enum\WebhookEvent;
use App\Entity\Webhook;
use App\Entity\WebhookDelivery;
use App\Message\Command\Config\GrantPermission;
use App\Message\Command\Webhook\AddWebhook;
use App\Message\CommandBus;
use App\Message\Webhook\DeliverWebhook;
use App\Repository\WebhookRepository;
use App\Security\Permission;
use App\Tests\Scene\ShopScene;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The webhooks of the shop, in the configuration of the project: Thomas
 * manages Maison Dupont, Nadia develops on the shop, Claire is its client.
 */
final class WebhookSettingsTest extends WebTestCase
{
    private KernelBrowser $client;
    private ShopScene $scene;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testThePagesAreInTheConfigurationOfTheProjectForItsManagerOnly(): void
    {
        $this->signInAs('thomas.girard@cairn.test');
        $this->client->request('GET', '/MD/SPT/issues');
        self::assertSelectorExists('aside a[href="/MD/SPT/settings/webhooks"]');
        $this->client->request('GET', '/MD/SPT/settings/webhooks');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'No webhook yet');

        $webhook = $this->webhook();
        $id = $webhook->getId();
        foreach (['nadia.benali@cairn.test', 'claire.martin@maison-dupont.test'] as $email) {
            $this->signInAs($email);
            $this->client->request('GET', '/MD/SPT/issues');
            self::assertSelectorNotExists('a[href="/MD/SPT/settings/webhooks"]');
            foreach (['GET /MD/SPT/settings/webhooks', 'GET /MD/SPT/settings/webhooks/new', "GET /MD/SPT/settings/webhook/$id", "GET /MD/SPT/settings/webhook/$id/edit", "GET /MD/SPT/settings/webhook/$id/remove", "POST /MD/SPT/settings/webhook/$id/delete", "POST /MD/SPT/settings/webhook/$id/test", "POST /MD/SPT/settings/webhook/$id/secret", "POST /MD/SPT/settings/webhook/$id/deactivate"] as $request) {
                $this->client->request(...explode(' ', $request));
                self::assertResponseStatusCodeSame(403, $email.' '.$request);
            }
        }
        self::assertTrue($webhook->isActive());
    }

    public function testThePermissionOfTheWebhooksOpensTheirPagesAndNoOther(): void
    {
        self::getContainer()->get(CommandBus::class)->dispatch(new GrantPermission('developer', Permission::WebhookManage));
        $this->signInAs('nadia.benali@cairn.test');

        $this->client->request('GET', '/MD/SPT/issues');
        self::assertSelectorExists('aside a[href="/MD/SPT/settings/webhooks"]');
        self::assertSelectorNotExists('aside a[href="/MD/SPT/settings/general"]');
        $this->client->request('GET', '/MD/SPT/settings/webhooks');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/MD/SPT/settings/general');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheManagerDeclaresAWebhookAndLandsOnItsPageWithItsSecret(): void
    {
        $this->signInAs('thomas.girard@cairn.test');
        $this->client->request('GET', '/MD/SPT/settings/webhooks');
        $this->client->clickLink('New webhook');
        self::assertSelectorExists('turbo-frame#modal form[action="/MD/SPT/settings/webhooks/new"]');

        $this->submitWebhook('Add the webhook', 'not an address', [WebhookEvent::PlaceChanged]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="webhook"]', 'must be one of the web');
        foreach (['ftp://hooks.example.com/cairn', 'https://user:pass@hooks.example.com/cairn'] as $url) {
            $this->submitWebhook('Add the webhook', $url, [WebhookEvent::PlaceChanged]);
            self::assertResponseStatusCodeSame(422, $url);
        }
        $this->submitWebhook('Add the webhook', 'https://hooks.example.com/cairn', []);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="webhook"]', 'Choose at least one event');

        $this->submitWebhook('Add the webhook', ' https://hooks.example.com/cairn ', [WebhookEvent::PlaceChanged, WebhookEvent::CommentAdded]);
        $webhook = self::getContainer()->get(WebhookRepository::class)->findOneBy([]);
        self::assertInstanceOf(Webhook::class, $webhook);
        self::assertResponseRedirects('/MD/SPT/settings/webhook/'.$webhook->getId());
        self::assertSame('https://hooks.example.com/cairn', $webhook->getUrl());
        self::assertSame([WebhookEvent::PlaceChanged, WebhookEvent::CommentAdded], $webhook->getEvents());

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Webhook added');
        self::assertSelectorTextSame('[data-test="webhook-secret"]', $webhook->getSecret());
        self::assertSelectorTextContains('main', 'Step changed');
        self::assertSelectorTextContains('main', 'Comment added');
        self::assertSelectorTextContains('main', 'Nothing sent yet');
    }

    public function testTheManagerChangesAWebhookInItsDialog(): void
    {
        $webhook = $this->webhook();
        $this->signInAs('thomas.girard@cairn.test');

        $this->client->request('GET', '/MD/SPT/settings/webhook/'.$webhook->getId());
        $this->client->click($this->client->getCrawler()->filter('a[data-turbo-frame="modal"][href$="/edit"]')->link());
        self::assertSelectorExists(\sprintf('turbo-frame#modal form[action="/MD/SPT/settings/webhook/%d/edit"]', $webhook->getId()));
        $this->submitWebhook('Save', 'https://hooks.example.com/v2', [WebhookEvent::IssueCreated]);

        self::assertResponseRedirects('/MD/SPT/settings/webhook/'.$webhook->getId());
        $webhook = $this->fresh($webhook);
        self::assertSame('https://hooks.example.com/v2', $webhook->getUrl());
        self::assertSame([WebhookEvent::IssueCreated], $webhook->getEvents());
    }

    public function testTheSwitchTheTestAndTheSecretAreCommandsOfTheirOwn(): void
    {
        $webhook = $this->webhook();
        $secret = $webhook->getSecret();
        $this->signInAs('thomas.girard@cairn.test');
        $path = '/MD/SPT/settings/webhook/'.$webhook->getId();

        $this->client->request('GET', '/MD/SPT/settings/webhooks');
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/deactivate"]')->form());
        self::assertResponseRedirects('/MD/SPT/settings/webhooks');
        self::assertFalse($this->fresh($webhook)->isActive());

        $this->client->request('GET', $path);
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/activate"]')->form());
        self::assertResponseRedirects($path);
        self::assertTrue($this->fresh($webhook)->isActive());

        $this->client->request('GET', $path);
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/test"]')->form());
        self::assertResponseRedirects($path);
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $pings = [];
        foreach ($async->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof DeliverWebhook) {
                $pings[] = $message->event;
            }
        }
        self::assertSame([WebhookEvent::Ping], $pings);

        $this->client->request('GET', $path);
        $this->client->submit($this->client->getCrawler()->filter('form[action$="/secret"]')->form());
        self::assertResponseRedirects($path);
        self::assertNotSame($secret, $this->fresh($webhook)->getSecret());
    }

    public function testTheLatestDeliveriesShowWhatHappened(): void
    {
        $webhook = $this->webhook();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new WebhookDelivery($webhook, 'd-1', WebhookEvent::PlaceChanged, 'MD-SPT-1', 1, DeliveryOutcome::Retrying, 500, 'HTTP 500'));
        $entityManager->persist(new WebhookDelivery($webhook, 'd-1', WebhookEvent::PlaceChanged, 'MD-SPT-1', 2, DeliveryOutcome::Delivered, null, null));
        $entityManager->flush();
        $this->signInAs('thomas.girard@cairn.test');

        $this->client->request('GET', '/MD/SPT/settings/webhooks');
        self::assertSelectorTextContains('main li', 'Delivered');

        $this->client->request('GET', '/MD/SPT/settings/webhook/'.$webhook->getId());
        self::assertSelectorCount(2, '[data-test="webhook-deliveries"] li');
        self::assertSelectorTextContains('[data-test="webhook-deliveries"] li:first-child', 'Delivered');
        self::assertSelectorTextContains('[data-test="webhook-deliveries"] li:first-child', 'MD-SPT-1');
        self::assertSelectorTextContains('[data-test="webhook-deliveries"] li:last-child', 'HTTP 500');
    }

    public function testRemovingAWebhookAsksAgainInADialog(): void
    {
        $webhook = $this->webhook();
        $id = $webhook->getId();
        $this->signInAs('thomas.girard@cairn.test');

        $this->client->request('GET', '/MD/SPT/settings/webhook/'.$id);
        self::assertSelectorNotExists('form[action$="/delete"]', 'nothing on the page removes a webhook at once');
        $this->client->click($this->client->getCrawler()->filter('a[data-turbo-frame="modal"][href$="/remove"]')->link());
        self::assertSelectorTextContains('[role="dialog"]', 'https://hooks.example.com/cairn');
        $this->client->submitForm('Remove the webhook');

        self::assertResponseRedirects('/MD/SPT/settings/webhooks');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(self::getContainer()->get(WebhookRepository::class)->find($id));
    }

    public function testAWebhookOfAnotherProjectIsNotFoundHere(): void
    {
        $thomas = $this->scene->user('thomas.girard@cairn.test');
        $intranet = self::getContainer()->get(CommandBus::class)->dispatch(new AddWebhook((int) $thomas->getId(), (int) $this->scene->intranet->getId(), 'https://hooks.example.com/intranet', [WebhookEvent::IssueCreated]));
        \assert($intranet instanceof Webhook);
        $this->signInAs('thomas.girard@cairn.test');

        foreach (['GET /MD/SPT/settings/webhook/%d', 'GET /MD/SPT/settings/webhook/%d/edit', 'GET /MD/SPT/settings/webhook/%d/remove'] as $request) {
            $this->client->request(...explode(' ', \sprintf($request, $intranet->getId())));
            self::assertResponseStatusCodeSame(404, $request);
        }
        $this->client->request('GET', '/MD/INT/settings/webhook/'.$intranet->getId());
        self::assertResponseIsSuccessful();
    }

    private function webhook(): Webhook
    {
        $thomas = $this->scene->user('thomas.girard@cairn.test');
        $webhook = self::getContainer()->get(CommandBus::class)->dispatch(new AddWebhook((int) $thomas->getId(), (int) $this->scene->issue('MD-SPT-1')->getProject()->getId(), 'https://hooks.example.com/cairn', [WebhookEvent::PlaceChanged]));
        \assert($webhook instanceof Webhook);

        return $webhook;
    }

    /**
     * Fills the form of the open dialog as a person would: the address, and exactly these events ticked.
     *
     * @param list<WebhookEvent> $events
     */
    private function submitWebhook(string $button, string $url, array $events): void
    {
        $form = $this->client->getCrawler()->selectButton($button)->form();
        $form['webhook[url]'] = $url;
        $checkboxes = $form['webhook[events]'];
        \assert(\is_array($checkboxes));
        $wanted = array_map(static fn (WebhookEvent $event): string => $event->value, $events);
        foreach ($checkboxes as $checkbox) {
            \assert($checkbox instanceof ChoiceFormField);
            \in_array($checkbox->availableOptionValues()[0], $wanted, true) ? $checkbox->tick() : $checkbox->untick();
        }
        $this->client->submit($form);
    }

    /**
     * The webhook as the request left it: the client's requests run on a kernel of their own.
     */
    private function fresh(Webhook $webhook): Webhook
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(Webhook::class, $webhook->getId()) ?? throw new \LogicException('The webhook is gone.');
    }

    private function signInAs(string $email): void
    {
        $this->client->loginUser($this->scene->user($email));
    }
}
