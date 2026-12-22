<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Command\Issue;

use App\Entity\Enum\JournalEntryType;
use App\Entity\ErrorReference;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Message\Command\Issue\AddErrorReference;
use App\Message\Command\Issue\RemoveErrorReference;
use App\Message\CommandBus;
use App\Message\Query\Issue\ListErrorReferences;
use App\Message\QueryBus;
use App\MessageHandler\Command\Issue\ErrorReferenceException;
use App\Tests\KernelHelpers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * AddErrorReference and RemoveErrorReference: `issue.link_errors` for the
 * manager and the developer; the client reads nothing of it.
 */
final class ErrorReferenceHandlersTest extends KernelTestCase
{
    use KernelHelpers;

    private const string URL = 'https://glitchtip.example.com/agency/issues/1234';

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
    }

    public function testAnErrorIsAttachedAndJournaledPrivately(): void
    {
        $error = $this->add(self::URL, '  SQLSTATE[42S22] on export  ');

        self::assertSame('SQLSTATE[42S22] on export', $error->getTitle());
        self::assertSame($this->export, $error->getIssue());
        $entry = $this->lastEntry(JournalEntryType::ErrorReferenced);
        self::assertTrue($entry->isPrivate(), 'the client must not read it');
        self::assertSame(['label' => 'SQLSTATE[42S22] on export', 'url' => self::URL], $entry->getData());
    }

    public function testWithoutATitleTheErrorReadsByItsHostAndItsId(): void
    {
        $error = $this->add(self::URL, '   ');

        self::assertNull($error->getTitle());
        self::assertSame('glitchtip.example.com · #1234', $error->getLabel());
        self::assertSame('glitchtip.example.com · #1234', $this->lastEntry(JournalEntryType::ErrorReferenced)->getData()['label']);
    }

    public function testTheSameAddressIsNotAttachedTwice(): void
    {
        $this->add(self::URL);

        $this->expectException(ErrorReferenceException::class);
        $this->add(self::URL);
    }

    public function testOnlyAWebAddressIsTaken(): void
    {
        foreach (['javascript:alert(1)', 'ftp://tracker.example.com/issues/1', 'not an address', ''] as $url) {
            try {
                $this->add($url);
                self::fail(\sprintf('"%s" is refused', $url));
            } catch (ValidationFailedException) {
            }
        }
        self::assertSame(0, $this->entityManager->getRepository(ErrorReference::class)->count([]));
    }

    public function testAClientMayNotAttachNorSeeAnError(): void
    {
        $error = $this->add(self::URL);

        try {
            $this->commands->dispatch(new AddErrorReference((int) $this->fixtures->client->getId(), $this->export->getKey(), 'https://sentry.example.com/issues/1'));
            self::fail('the client holds no such right');
        } catch (AccessDeniedException) {
        }
        try {
            $this->commands->dispatch(new RemoveErrorReference((int) $this->fixtures->client->getId(), (int) $error->getId()));
            self::fail('the error does not exist for the client');
        } catch (ErrorReferenceException) {
        }

        $queries = self::getContainer()->get(QueryBus::class);
        self::assertSame([], $queries->ask(new ListErrorReferences($this->fixtures->client, $this->export)));
        self::assertSame([$error], $queries->ask(new ListErrorReferences($this->fixtures->developer, $this->export)));
    }

    public function testRemovingAnErrorDeletesItAndJournalsIt(): void
    {
        $error = $this->add(self::URL, 'Boom');
        $id = (int) $error->getId();

        $this->commands->dispatch(new RemoveErrorReference((int) $this->fixtures->manager->getId(), $id));

        self::assertNull($this->entityManager->find(ErrorReference::class, $id));
        $entry = $this->lastEntry(JournalEntryType::ErrorUnreferenced);
        self::assertTrue($entry->isPrivate());
        self::assertSame('Boom', $entry->getData()['label']);
    }

    public function testRemovingAnUnknownErrorIsRefused(): void
    {
        $this->expectException(ErrorReferenceException::class);
        $this->commands->dispatch(new RemoveErrorReference((int) $this->fixtures->manager->getId(), 999999));
    }

    private function add(string $url, ?string $title = null): ErrorReference
    {
        $error = $this->commands->dispatch(new AddErrorReference((int) $this->fixtures->developer->getId(), $this->export->getKey(), $url, $title));
        self::assertInstanceOf(ErrorReference::class, $error);

        return $error;
    }

    private function lastEntry(JournalEntryType $type): JournalEntry
    {
        $entry = $this->entityManager->getRepository(JournalEntry::class)->findOneBy(['issue' => $this->export, 'type' => $type], ['id' => 'DESC']);
        self::assertNotNull($entry);

        return $entry;
    }
}
