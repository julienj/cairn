<?php

declare(strict_types=1);

namespace App\Forge;

use App\Entity\CodeRepository;
use App\Entity\Project;
use App\Repository\CodeRepositoryRepository;
use App\Repository\RepositoryEnvironmentRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The environments a rule of a project may be told to react to: those the
 * forge lists for its linked repositories, and those a deployment was
 * already seen to go to (which the forge may no longer list). The forge
 * is asked at most once in a few minutes for a repository, and for a
 * little less than that when it did not answer (no instance token, a
 * refusal, unreachable), so that a rule form never waits on it twice. A
 * forge that does not answer only leaves the environments seen.
 */
final class RepositoryEnvironments
{
    private const int TTL = 300;
    private const int TTL_WHEN_REFUSED = 60;

    public function __construct(
        private readonly CodeRepositoryRepository $repositories,
        private readonly RepositoryEnvironmentRepository $seen,
        private readonly ForgeApiLocator $apis,
        #[Autowire(service: 'cache.app')]
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return list<string> sorted, each once
     */
    public function of(Project $project): array
    {
        $names = array_fill_keys($this->seen->findNamesByProject($project), true);
        foreach ($this->repositories->findByProject($project) as $repository) {
            foreach ($this->listed($repository) as $name) {
                $names[$name] = true;
            }
        }
        $names = array_map(strval(...), array_keys($names));
        natcasesort($names);

        return array_values($names);
    }

    /**
     * @return list<string>
     */
    private function listed(CodeRepository $repository): array
    {
        $api = $this->apis->for($repository->getForge());
        if (!$api->isConfigured()) {
            return [];
        }

        return $this->cache->get(
            'forge_environments_'.hash('xxh128', $repository->getForge()->value.'/'.$repository->getPath()),
            static function (ItemInterface $item) use ($api, $repository): array {
                try {
                    $item->expiresAfter(self::TTL);

                    return $api->environments($repository->getPath());
                } catch (ForgeApiException) {
                    $item->expiresAfter(self::TTL_WHEN_REFUSED);

                    return [];
                }
            },
        );
    }
}
