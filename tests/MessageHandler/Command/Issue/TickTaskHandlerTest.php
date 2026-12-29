<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Command\Issue;

use App\Entity\Enum\JournalEntryType;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Message\Command\Issue\TickTask;
use App\Message\Command\Issue\UpdateIssue;
use App\Message\CommandBus;
use App\Message\Notification\NotifyIssueChange;
use App\MessageHandler\Command\Issue\IssueTaskException;
use App\Tests\KernelHelpers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * TickTask. The client wrote the issue, the manager holds issue.edit, the
 * developer may do neither.
 */
final class TickTaskHandlerTest extends KernelTestCase
{
    use KernelHelpers;

    private const string DESCRIPTION = "Before the release:\r\n\r\n- [ ] write the test\r\n- [x] fix the export\r\n";

    private CommandBus $commands;
    private EntityManagerInterface $entityManager;
    private IssueFixtures $fixtures;
    private Issue $issue;

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->fixtures = new IssueFixtures($this->entityManager, $this->commands);
        $this->issue = $this->fixtures->createIssue($this->fixtures->client);
        $this->commands->dispatch(new UpdateIssue((int) $this->fixtures->client->getId(), $this->issue->getKey(), description: self::DESCRIPTION));
    }

    public function testABoxIsTickedAndUntickedAndNothingElseChanges(): void
    {
        $this->tick(3, 'write the test', true);
        self::assertSame(str_replace('[ ]', '[x]', self::DESCRIPTION), $this->description());
        $entry = $this->ticks()[0];
        self::assertSame(['text' => 'write the test', 'done' => true], $entry->getData());
        self::assertTrue($entry->isPrivate(), 'its words may outlive the description');

        $this->tick(4, 'fix the export', false, (int) $this->fixtures->manager->getId());
        self::assertSame("Before the release:\r\n\r\n- [x] write the test\r\n- [ ] fix the export\r\n", $this->description());
    }

    public function testATickNotifiesNobody(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $async->reset();

        $this->tick(3, 'write the test', true);

        foreach ($async->getSent() as $envelope) {
            self::assertNotInstanceOf(NotifyIssueChange::class, $envelope->getMessage());
        }
    }

    public function testABoxAlreadyAsAskedIsLeftAlone(): void
    {
        $this->tick(4, 'fix the export', true);

        self::assertSame(self::DESCRIPTION, $this->description());
        self::assertSame([], $this->ticks());
    }

    public function testWhatSomeoneElseWroteInBetweenStays(): void
    {
        $meanwhile = "- [ ] write the test\n\n- [ ] another item\n- [ ] kept";
        // written by another process: the entity in memory does not know of it
        $this->entityManager->getConnection()->update('issue', ['description' => $meanwhile], ['id' => $this->issue->getId()]);

        try {
            $this->tick(3, 'write the test', true);
            self::fail('Another item stands on that line.');
        } catch (IssueTaskException) {
        }
        self::assertSame($meanwhile, $this->description());

        $this->tick(4, 'kept', true);
        self::assertSame("- [ ] write the test\n\n- [ ] another item\n- [x] kept", $this->description());
    }

    public function testALineWithoutABoxIsRefused(): void
    {
        foreach ([1, 99] as $line) {
            try {
                $this->tick($line, 'Before the release:', true);
                self::fail('There is no box there.');
            } catch (IssueTaskException) {
            }
        }
        self::assertSame(self::DESCRIPTION, $this->description());
    }

    public function testWhoMayNotEditTheDescriptionTicksNothing(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->tick(3, 'write the test', true, (int) $this->fixtures->developer->getId());
    }

    private function tick(int $line, string $text, bool $done, ?int $actorId = null): void
    {
        $this->commands->dispatch(new TickTask($actorId ?? (int) $this->fixtures->client->getId(), $this->issue->getKey(), $line, $text, $done));
    }

    private function description(): string
    {
        return (string) $this->entityManager->getConnection()->fetchOne('SELECT description FROM issue WHERE id = ?', [$this->issue->getId()]);
    }

    /**
     * @return list<JournalEntry>
     */
    private function ticks(): array
    {
        return $this->entityManager->getRepository(JournalEntry::class)->findBy(['issue' => $this->issue, 'type' => JournalEntryType::TaskTicked]);
    }
}
