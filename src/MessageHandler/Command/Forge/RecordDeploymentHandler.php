<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Forge;

use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Entity\RepositoryEnvironment;
use App\Event\CodeReferenced;
use App\Forge\ForgeApiException;
use App\Forge\ForgeApiLocator;
use App\Forge\IssueKeyParser;
use App\Message\Command\Forge\RecordDeployment;
use App\MessageHandler\Command\Issue\IssueHandlerSupport;
use App\Repository\CodeRepositoryRepository;
use App\Repository\IssueRepository;
use App\Repository\RepositoryEnvironmentRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Journals a deployment on the issues it shipped. A deployment names a
 * commit only, so the issues are those the commits between the previous
 * deployment of the environment and this one mention (the forge's API
 * tells which). The first deployment seen of an environment, and one
 * seen again, only say where to count from. When the forge cannot answer
 * (no instance token, or it refused), nothing is journaled; without a
 * token the environment still moves on, but after a refusal it stays
 * where it was, so that the next deployment covers what this one shipped
 * too. A key of another project, or of an issue that does not exist, is
 * left out.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class RecordDeploymentHandler
{
    public function __construct(
        private readonly CodeRepositoryRepository $repositories,
        private readonly RepositoryEnvironmentRepository $environments,
        private readonly IssueRepository $issues,
        private readonly IssueKeyParser $keys,
        private readonly ForgeApiLocator $apis,
        private readonly IssueHandlerSupport $support,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<Issue> the issues the deployment shipped
     */
    public function __invoke(RecordDeployment $command): array
    {
        $repository = $this->repositories->find($command->codeRepositoryId);
        if (null === $repository || $repository->getProject()->isReadOnly()) {
            $this->logger->info('Forge deployment ignored.', ['repository' => $command->codeRepositoryId, 'environment' => $command->environment]);

            return [];
        }

        $environment = $this->environments->findOne($repository, $command->environment);
        if (null === $environment) {
            $this->entityManager->persist(new RepositoryEnvironment($repository, $command->environment, $command->sha));

            return [];
        }
        // Two deliveries of an environment handled at once would both count from the same commit, and journal twice: the second waits, and reads where the first left it.
        $this->entityManager->refresh($environment, LockMode::PESSIMISTIC_WRITE);
        if ($environment->getSha() === $command->sha) {
            return [];
        }

        $api = $this->apis->for($repository->getForge());
        $commits = [];
        if ($api->isConfigured()) {
            try {
                $commits = $api->commitsBetween($repository->getPath(), $environment->getSha(), $command->sha);
            } catch (ForgeApiException $e) {
                $this->logger->warning('The commits of a deployment could not be read from the forge: the next one will cover them.', ['repository' => $repository->getPath(), 'environment' => $command->environment, 'exception' => $e]);

                return [];
            }
        } else {
            $this->logger->info('A deployment cannot be told from its commits without an instance token.', ['repository' => $repository->getPath()]);
        }
        $environment->deploy($command->sha);

        $keys = [];
        foreach ($commits as $commit) {
            foreach ($this->keys->keys($commit->message) as $key) {
                $keys[$key] = true;
            }
        }
        $shipped = [];
        foreach (array_keys($keys) as $key) {
            $issue = $this->issues->findOneByKey($key);
            if (null === $issue || $issue->getProject() !== $repository->getProject()) {
                continue;
            }
            $this->support->record(new CodeReferenced($issue, [JournalEntry::deployed($issue, $repository->getForge(), $repository->getPath(), $command->environment, $command->url, $command->sha)]));
            $shipped[] = $issue;
        }

        return $shipped;
    }
}
