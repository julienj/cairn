<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Issue;

use App\Entity\ErrorReference;
use App\Message\Command\ErrorTracker\AddErrorTracker;
use App\Message\Command\Issue\AddErrorReference;
use App\Message\CommandBus;
use App\Tests\ErrorTracker\TrackerAnswers;
use App\Tests\Scene\ShopScene;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * On MD-SPT-4 of the scene: Nadia develops on the shop, Claire is its client.
 */
final class ErrorReferencesTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    private ShopScene $scene;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->scene = ShopScene::load(self::getContainer());
    }

    public function testADeveloperAttachesAnErrorFromAnEmptyCard(): void
    {
        $component = $this->errors('nadia.benali@cairn.test');
        self::assertStringContainsString('Attach an error', (string) $component->render(), 'the card is there to add the first one');

        $component->call('open')->set('url', 'https://sentry.example.com/issues/42')->set('title', 'TypeError in cart')->call('add');
        $render = $component->render();

        self::assertNotNull($component->getEmittedEvent($render, 'issue:changed'));
        self::assertStringContainsString('TypeError in cart', (string) $render);
        self::assertStringContainsString('href="https://sentry.example.com/issues/42"', (string) $render);
        self::assertCount(1, $this->repository()->findAll());
    }

    public function testAnAddressThatIsNoWebAddressIsToldNotSaved(): void
    {
        $component = $this->errors('nadia.benali@cairn.test');

        $component->call('open')->set('url', 'javascript:alert(1)')->call('add');

        self::assertStringContainsString('starting with http:// or https://', (string) $component->render());
        self::assertSame(0, $this->repository()->count([]));
    }

    public function testWhatTheTrackerSaidIsShownAndReadAgainOnDemand(): void
    {
        $thomas = (int) $this->scene->user('thomas.girard@cairn.test')->getId();
        $nadia = (int) $this->scene->user('nadia.benali@cairn.test')->getId();
        $commands = self::getContainer()->get(CommandBus::class);
        $commands->dispatch(new AddErrorTracker($thomas, (int) $this->scene->issue('MD-SPT-4')->getProject()->getId(), 'https://sentry.example.com', 'secret'));
        $answer = ['title' => 'TypeError in cart', 'status' => 'unresolved', 'count' => '152', 'userCount' => 1, 'lastSeen' => '2026-12-14T09:30:00Z'];
        TrackerAnswers::answer($answer);
        $error = $commands->dispatch(new AddErrorReference($nadia, 'MD-SPT-4', 'https://sentry.example.com/issues/42/'));
        self::assertInstanceOf(ErrorReference::class, $error);

        $component = $this->errors('nadia.benali@cairn.test');
        $render = (string) $component->render();
        self::assertStringContainsString('Unresolved', $render);
        self::assertStringContainsString('152 occurrences', $render);
        self::assertStringContainsString('1 user', $render);

        TrackerAnswers::answer(['title' => 'TypeError in cart', 'status' => 'resolved', 'count' => '153']);
        $component->call('refreshError', ['id' => $error->getId()]);
        $render = (string) $component->render();
        self::assertStringContainsString('Resolved', $render);
        self::assertStringContainsString('153 occurrences', $render);
        self::assertNotNull($component->getEmittedEvent($component->render(), 'issue:changed'));

        TrackerAnswers::answer(new MockResponse('', ['http_code' => 401]));
        $component->call('refreshError', ['id' => $error->getId()]);
        self::assertStringContainsString('did not answer, or refused the token', (string) $component->render());
    }

    public function testAClientSeesNothingOfIt(): void
    {
        $nadia = (int) $this->scene->user('nadia.benali@cairn.test')->getId();
        self::getContainer()->get(CommandBus::class)->dispatch(new AddErrorReference($nadia, 'MD-SPT-4', 'https://sentry.example.com/issues/42', 'TypeError in cart'));

        $render = (string) $this->errors('claire.martin@maison-dupont.test')->render();

        self::assertStringNotContainsString('TypeError in cart', $render);
        self::assertStringNotContainsString('sentry.example.com', $render);
        self::assertStringNotContainsString('data-live-action-param="open"', $render);
    }

    public function testAnErrorIsTakenOffAfterConfirmingInPlace(): void
    {
        $nadia = (int) $this->scene->user('nadia.benali@cairn.test')->getId();
        $error = self::getContainer()->get(CommandBus::class)->dispatch(new AddErrorReference($nadia, 'MD-SPT-4', 'https://sentry.example.com/issues/42', 'TypeError in cart'));
        self::assertInstanceOf(ErrorReference::class, $error);
        $component = $this->errors('nadia.benali@cairn.test');

        $component->call('confirmRemove', ['id' => $error->getId()]);
        self::assertStringContainsString('Take this error off?', (string) $component->render());
        $component->call('remove');

        self::assertStringNotContainsString('TypeError in cart', (string) $component->render());
        self::assertSame(0, $this->repository()->count([]));
    }

    protected function tearDown(): void
    {
        TrackerAnswers::reset();
        parent::tearDown();
    }

    private function errors(string $email): TestLiveComponent
    {
        return $this->createLiveComponent('Issue:ErrorReferences', ['issue' => $this->scene->issue('MD-SPT-4')])->actingAs($this->scene->user($email));
    }

    /**
     * @return EntityRepository<ErrorReference>
     */
    private function repository(): EntityRepository
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(ErrorReference::class);
    }
}
