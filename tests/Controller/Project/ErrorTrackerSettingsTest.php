<?php

declare(strict_types=1);

namespace App\Tests\Controller\Project;

use App\Entity\ErrorTracker;
use App\Message\Command\ErrorTracker\AddErrorTracker;
use App\Message\CommandBus;
use App\Repository\ErrorTrackerRepository;
use App\Tests\Scene\ShopScene;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The error trackers of the shop, in the configuration of the project:
 * Thomas manages Maison Dupont, Nadia develops on the shop, Claire is its
 * client.
 */
final class ErrorTrackerSettingsTest extends WebTestCase
{
    private KernelBrowser $client;
    private ShopScene $scene;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testThePageIsInTheConfigurationOfTheProjectForItsManagerOnly(): void
    {
        $tracker = $this->tracker('https://sentry.example.com');

        $this->signInAs('thomas.girard@cairn.test');
        $this->client->request('GET', '/MD/SPT/issues');
        self::assertSelectorExists('a[href="/MD/SPT/settings/error-trackers"]');
        $this->client->request('GET', '/MD/SPT/settings/error-trackers');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'sentry.example.com');

        foreach (['nadia.benali@cairn.test', 'claire.martin@maison-dupont.test'] as $email) {
            $this->signInAs($email);
            $this->client->request('GET', '/MD/SPT/issues');
            self::assertSelectorNotExists('a[href="/MD/SPT/settings/error-trackers"]');
            foreach (['GET /MD/SPT/settings/error-trackers', 'GET /MD/SPT/settings/error-trackers/new', \sprintf('GET /MD/SPT/settings/error-trackers/%d/remove', $tracker->getId()), \sprintf('POST /MD/SPT/settings/error-trackers/%d/delete', $tracker->getId())] as $request) {
                $this->client->request(...explode(' ', $request));
                self::assertResponseStatusCodeSame(403, $email.' '.$request);
            }
        }
    }

    public function testTheManagerDeclaresATrackerAndTheTokenIsNeverDrawn(): void
    {
        $this->signInAs('thomas.girard@cairn.test');
        $this->client->request('GET', '/MD/SPT/settings/error-trackers');
        self::assertSelectorTextContains('main', 'No tracker yet');
        $this->client->clickLink('Declare a tracker');
        self::assertSelectorExists('turbo-frame#modal form[action="/MD/SPT/settings/error-trackers/new"]');

        $this->client->submitForm('Declare the tracker', ['error_tracker[address]' => 'sentry.example.com', 'error_tracker[token]' => 'abc']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="error_tracker"]', 'not the address of a tracker');

        $this->client->submitForm('Declare the tracker', ['error_tracker[address]' => 'https://Sentry.Example.com/organizations/agency/issues/1/', 'error_tracker[token]' => 'tok-very-secret']);
        self::assertResponseRedirects('/MD/SPT/settings/error-trackers');
        $trackers = self::getContainer()->get(ErrorTrackerRepository::class)->findByProject($this->scene->issue('MD-SPT-1')->getProject());
        self::assertSame(['https://sentry.example.com'], array_map(static fn (ErrorTracker $tracker): string => $tracker->getOrigin(), $trackers));

        $page = (string) $this->client->followRedirect()->html();
        self::assertSelectorTextContains('body', 'Tracker https://sentry.example.com declared.');
        self::assertStringNotContainsString('tok-very-secret', $page);

        $this->client->clickLink('Declare a tracker');
        $this->client->submitForm('Declare the tracker', ['error_tracker[address]' => 'https://sentry.example.com', 'error_tracker[token]' => 'other']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="error_tracker"]', 'already declares');
        self::assertStringNotContainsString('other', (string) $this->client->getResponse()->getContent() ?: '', 'a refused form does not give the token back');
    }

    public function testRemovingATrackerAsksAgainFirst(): void
    {
        $tracker = $this->tracker('https://sentry.example.com');
        $this->signInAs('thomas.girard@cairn.test');
        $this->client->request('GET', '/MD/SPT/settings/error-trackers');
        self::assertSelectorNotExists('form[action$="/delete"]');

        $this->client->click($this->client->getCrawler()->filter(\sprintf('a[data-turbo-frame="modal"][href="/MD/SPT/settings/error-trackers/%d/remove"]', $tracker->getId()))->link());
        self::assertSelectorTextContains('[role="dialog"]', 'https://sentry.example.com');
        $this->client->submitForm('Remove the tracker');
        self::assertResponseRedirects('/MD/SPT/settings/error-trackers');

        self::assertSame([], self::getContainer()->get(ErrorTrackerRepository::class)->findAll());
    }

    private function tracker(string $address): ErrorTracker
    {
        $thomas = $this->scene->user('thomas.girard@cairn.test');
        $tracker = self::getContainer()->get(CommandBus::class)->dispatch(new AddErrorTracker((int) $thomas->getId(), (int) $this->scene->issue('MD-SPT-1')->getProject()->getId(), $address, 'secret'));
        \assert($tracker instanceof ErrorTracker);

        return $tracker;
    }

    private function signInAs(string $email): void
    {
        $this->client->loginUser($this->scene->user($email));
    }
}
