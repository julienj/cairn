<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Command\Forge;

use App\Entity\Enum\JournalEntryType;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Message\Command\Forge\RecordDeployment;
use App\Message\CommandBus;
use App\Tests\KernelHelpers;
use App\Tests\MessageHandler\Command\Issue\IssueFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\ValidationFailedException;

final class RecordDeploymentHandlerTest extends KernelTestCase
{
    use KernelHelpers;

    private const string SHA = 'da1560886d4f094c3e6c9ef40349f7d38b5d27d7';

    private CommandBus $commands;
    private IssueFixtures $fixtures;
    private ForgeTestSupport $forge;

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->fixtures = new IssueFixtures($entityManager, $this->commands);
        $this->forge = new ForgeTestSupport($entityManager);
    }

    /**
     * @return list<JournalEntry>
     */
    private function deployments(Issue $issue): array
    {
        return array_values(array_filter($this->forge->journal($issue), static fn (JournalEntry $entry): bool => JournalEntryType::Deployed === $entry->getType()));
    }

    private function deploy(Issue $issue, int $repository, string $environment = 'production', string $sha = self::SHA, string $url = 'https://shop.example'): bool
    {
        return $this->commands->dispatch(new RecordDeployment($repository, $issue->getKey(), $environment, $sha, $url));
    }

    public function testADeploymentIsJournaledAsAPrivateEntryWithoutAuthor(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $repository = $this->forge->link($this->fixtures->access->shop);

        self::assertTrue($this->deploy($issue, (int) $repository->getId()));

        $entries = $this->deployments($issue);
        self::assertCount(1, $entries);
        self::assertNull($entries[0]->getAuthor());
        self::assertTrue($entries[0]->isPrivate());
        self::assertSame('production', $entries[0]->text('environment'));
        self::assertSame('maison-dupont/shop', $entries[0]->text('repository'));
        self::assertSame('da156088', $entries[0]->text('sha'));
        self::assertSame('https://shop.example', $entries[0]->text('url'));
    }

    public function testTheSameCommitDeployedAgainToTheSameEnvironmentIsJournaledOnce(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $repository = (int) $this->forge->link($this->fixtures->access->shop)->getId();

        self::assertTrue($this->deploy($issue, $repository));
        self::assertFalse($this->deploy($issue, $repository), 'a CI job run twice');
        self::assertTrue($this->deploy($issue, $repository, 'staging'), 'another environment');
        self::assertTrue($this->deploy($issue, $repository, sha: 'e4f5a6b7c8d9'), 'another commit');

        self::assertCount(3, $this->deployments($issue));
    }

    public function testAKeyTheRepositoryMayNotWriteOnLeavesNothing(): void
    {
        $repository = (int) $this->forge->link($this->fixtures->access->shop)->getId();
        $other = $this->fixtures->createIssue($this->fixtures->client);

        self::assertFalse($this->commands->dispatch(new RecordDeployment($repository, 'NC-CAT-3', 'production', self::SHA)), 'an unknown key');
        self::assertFalse($this->commands->dispatch(new RecordDeployment(0, $other->getKey(), 'production', self::SHA)), 'an unknown repository');
        self::assertSame([], $this->deployments($other));
    }

    public function testACommitIsAShaAndAnAddressIsOfTheWeb(): void
    {
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $repository = (int) $this->forge->link($this->fixtures->access->shop)->getId();

        foreach ([['main', ''], [self::SHA, 'javascript:alert(1)']] as [$sha, $url]) {
            try {
                $this->deploy($issue, $repository, sha: $sha, url: $url);
                self::fail('The deployment was not refused.');
            } catch (ValidationFailedException) {
                self::assertSame([], $this->deployments($issue));
            }
        }
    }
}
