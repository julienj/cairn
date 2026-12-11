<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Forge;

use App\Entity\JournalEntry;
use App\Event\CodeReferenced;
use App\Message\Command\Forge\RecordDeployment;
use App\MessageHandler\Command\Issue\IssueHandlerSupport;
use App\Repository\CodeRepositoryRepository;
use App\Repository\IssueRepository;
use App\Repository\JournalEntryRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Journals a deployment on an issue the commits shipped mention. The same
 * commit deployed again to the same environment (a CI job run twice) is
 * journaled once: the issue is locked while it is looked up, so two
 * deliveries at once do not both write it. A key the repository may not
 * write on ends quietly, as for commits.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class RecordDeploymentHandler
{
    public function __construct(
        private readonly CodeRepositoryRepository $repositories,
        private readonly IssueRepository $issues,
        private readonly JournalEntryRepository $journal,
        private readonly IssueHandlerSupport $support,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(RecordDeployment $command): bool
    {
        $repository = $this->repositories->find($command->codeRepositoryId);
        $issue = $this->issues->findOneByKey($command->issueKey);
        if (null === $repository || null === $issue || $issue->getProject() !== $repository->getProject() || $issue->getProject()->isReadOnly()) {
            $this->logger->info('Forge delivery ignored for this key.', ['repository' => $command->codeRepositoryId, 'key' => $command->issueKey]);

            return false;
        }

        $this->entityManager->lock($issue, LockMode::PESSIMISTIC_WRITE);
        if ($this->journal->hasDeployed($issue, $repository->getForge(), $repository->getPath(), $command->environment, $command->sha)) {
            return false;
        }
        $this->support->record(new CodeReferenced($issue, [JournalEntry::deployed($issue, $repository->getForge(), $repository->getPath(), $command->environment, $command->url, $command->sha)]));

        return true;
    }
}
