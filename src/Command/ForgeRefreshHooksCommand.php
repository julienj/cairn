<?php

declare(strict_types=1);

namespace App\Command;

use App\Forge\ForgeApiException;
use App\Forge\ForgeApiLocator;
use App\Repository\CodeRepositoryRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A webhook installed by an earlier version listens to what that version
 * read: this writes each one again as Cairn wants it today (deployments
 * included), keeping its secret. The hooks added by hand, or the instance
 * hook, are for their owner to change on the forge.
 */
#[AsCommand(name: 'app:forge:refresh-hooks', description: 'Rewrite the webhooks Cairn installed on the forges, so that they deliver everything Cairn reads')]
final class ForgeRefreshHooksCommand extends Command
{
    public function __construct(
        private readonly CodeRepositoryRepository $repositories,
        private readonly ForgeApiLocator $apis,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $done = $skipped = $failed = 0;
        foreach ($this->repositories->findInstalled() as $repository) {
            $api = $this->apis->for($repository->getForge());
            if (!$api->isConfigured()) {
                ++$skipped;
                continue;
            }
            try {
                $api->updateHookSecret($repository->getPath(), (string) $repository->getHookId(), $repository->getSecret());
                ++$done;
            } catch (ForgeApiException $e) {
                ++$failed;
                $io->warning(\sprintf('%s: %s', $repository->getPath(), $e->getMessage()));
            }
        }

        $message = \sprintf('%d webhook(s) rewritten, %d skipped for lack of an instance token, %d refused.', $done, $skipped, $failed);
        if ($failed > 0) {
            $io->error($message);

            return Command::FAILURE;
        }
        $io->success($message);

        return Command::SUCCESS;
    }
}
