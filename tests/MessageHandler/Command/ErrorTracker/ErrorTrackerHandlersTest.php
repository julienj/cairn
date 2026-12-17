<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Command\ErrorTracker;

use App\Entity\ErrorReference;
use App\Entity\ErrorTracker;
use App\Entity\Issue;
use App\Message\Command\ErrorTracker\AddErrorTracker;
use App\Message\Command\ErrorTracker\RemoveErrorTracker;
use App\Message\Command\Issue\AddErrorReference;
use App\Message\Command\Issue\RefreshErrorReference;
use App\Message\CommandBus;
use App\MessageHandler\Command\ErrorTracker\ErrorTrackerException;
use App\Tests\ErrorTracker\TrackerAnswers;
use App\Tests\KernelHelpers;
use App\Tests\MessageHandler\Command\Issue\IssueFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Declaring the trackers of a project, and what they say of the errors
 * attached to its issues: the manager declares, the developer attaches.
 */
final class ErrorTrackerHandlersTest extends KernelTestCase
{
    use KernelHelpers;

    private const string URL = 'https://sentry.example.com/organizations/agency/issues/4242/';

    private CommandBus $commands;
    private EntityManagerInterface $entityManager;
    private IssueFixtures $fixtures;
    private Issue $export;

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->fixtures = new IssueFixtures($this->entityManager, $this->commands);
        $this->export = $this->fixtures->createIssue($this->fixtures->client, title: 'Empty CSV export');
        TrackerAnswers::reset();
        TrackerAnswers::answer(['title' => 'TypeError in cart', 'status' => 'unresolved', 'count' => '152', 'userCount' => 12, 'level' => 'error', 'lastSeen' => '2026-12-14T09:30:00Z']);
    }

    protected function tearDown(): void
    {
        TrackerAnswers::reset();
        parent::tearDown();
    }

    public function testAManagerDeclaresATrackerByItsOriginOnly(): void
    {
        $tracker = $this->declare(' HTTPS://Sentry.Example.com:443/some/path ');

        self::assertSame('https://sentry.example.com', $tracker->getOrigin());
        self::assertSame('secret', $tracker->getToken());
    }

    public function testOnlyAWebAddressIsDeclaredOnceAndOnlyByWhoMayManageIt(): void
    {
        $this->declare('https://sentry.example.com');
        foreach (['sentry.example.com', 'ftp://sentry.example.com', 'not an address'] as $address) {
            try {
                $this->declare($address);
                self::fail($address.' is refused');
            } catch (ErrorTrackerException) {
            }
        }
        try {
            $this->declare('https://sentry.example.com');
            self::fail('declared twice');
        } catch (ErrorTrackerException) {
        }
        $this->expectException(AccessDeniedException::class);
        $this->commands->dispatch(new AddErrorTracker((int) $this->fixtures->developer->getId(), (int) $this->export->getProject()->getId(), 'https://glitchtip.example.com', 'secret'));
    }

    public function testAnErrorOfADeclaredTrackerIsReadWhenAttached(): void
    {
        $this->declare('https://sentry.example.com');

        $error = $this->attach(self::URL);

        self::assertSame('TypeError in cart', $error->getTitle(), 'the title read stands for the one that was not typed');
        self::assertSame(['unresolved', 152, 12, 'error'], [$error->getStatus(), $error->getEventCount(), $error->getUserCount(), $error->getLevel()]);
        self::assertNotNull($error->getFetchedAt());
        self::assertSame(['https://sentry.example.com/api/0/issues/4242/'], TrackerAnswers::$requested);
    }

    public function testATitleTypedByAPersonIsKept(): void
    {
        $this->declare('https://sentry.example.com');

        self::assertSame('My own words', $this->attach(self::URL, 'My own words')->getTitle());
    }

    public function testAnErrorOfAnUndeclaredTrackerIsAttachedWithoutBeingRead(): void
    {
        $this->declare('https://glitchtip.example.com');

        $error = $this->attach(self::URL);

        self::assertNull($error->getFetchedAt());
        self::assertNull($error->getStatus());
        self::assertSame([], TrackerAnswers::$requested, 'no request goes to an address nobody declared');
    }

    public function testATrackerThatFailsDoesNotKeepTheErrorFromBeingAttached(): void
    {
        $this->declare('https://sentry.example.com');
        TrackerAnswers::answer(new MockResponse('', ['http_code' => 401]));

        $error = $this->attach(self::URL);

        self::assertNull($error->getFetchedAt());
        self::assertSame(1, $this->entityManager->getRepository(ErrorReference::class)->count([]));
    }

    public function testAnErrorIsReadAgainOnDemand(): void
    {
        $error = $this->attach(self::URL);
        self::assertNull($error->getFetchedAt());
        try {
            $this->refresh($error);
            self::fail('no tracker is declared');
        } catch (ErrorTrackerException) {
        }

        $this->declare('https://sentry.example.com');
        $this->refresh($error);

        self::assertSame('unresolved', $error->getStatus());
        self::assertNotNull($error->getFetchedAt());

        TrackerAnswers::answer(new MockResponse('', ['http_code' => 500]));
        $this->expectException(ErrorTrackerException::class);
        $this->refresh($error);
    }

    public function testAClientMayNotReadAnErrorAgain(): void
    {
        $this->declare('https://sentry.example.com');
        $error = $this->attach(self::URL);

        $this->expectException(\App\MessageHandler\Command\Issue\ErrorReferenceException::class);
        $this->commands->dispatch(new RefreshErrorReference((int) $this->fixtures->client->getId(), (int) $error->getId()));
    }

    public function testRemovingATrackerLeavesTheErrorsAttachedWithWhatWasRead(): void
    {
        $tracker = $this->declare('https://sentry.example.com');
        $trackerId = (int) $tracker->getId();
        $error = $this->attach(self::URL);

        $this->commands->dispatch(new RemoveErrorTracker((int) $this->fixtures->manager->getId(), $trackerId));

        self::assertNull($this->entityManager->find(ErrorTracker::class, $trackerId));
        self::assertSame('unresolved', $error->getStatus());
        $this->expectException(ErrorTrackerException::class);
        $this->refresh($error);
    }

    public function testADeveloperMayNotRemoveATracker(): void
    {
        $tracker = $this->declare('https://sentry.example.com');

        $this->expectException(AccessDeniedException::class);
        $this->commands->dispatch(new RemoveErrorTracker((int) $this->fixtures->developer->getId(), (int) $tracker->getId()));
    }

    private function declare(string $address): ErrorTracker
    {
        $tracker = $this->commands->dispatch(new AddErrorTracker((int) $this->fixtures->manager->getId(), (int) $this->export->getProject()->getId(), $address, 'secret'));
        self::assertInstanceOf(ErrorTracker::class, $tracker);

        return $tracker;
    }

    private function attach(string $url, ?string $title = null): ErrorReference
    {
        $error = $this->commands->dispatch(new AddErrorReference((int) $this->fixtures->developer->getId(), $this->export->getKey(), $url, $title));
        self::assertInstanceOf(ErrorReference::class, $error);

        return $error;
    }

    private function refresh(ErrorReference $error): void
    {
        $this->commands->dispatch(new RefreshErrorReference((int) $this->fixtures->developer->getId(), (int) $error->getId()));
    }
}
