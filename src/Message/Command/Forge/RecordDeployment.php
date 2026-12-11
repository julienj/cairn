<?php

declare(strict_types=1);

namespace App\Message\Command\Forge;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * A CI reported that a commit mentioning one issue was deployed to an
 * environment of a linked repository. No actor: the CI acted. Handled by
 * RecordDeploymentHandler, which journals the deployment on the issue and
 * returns whether it did; an unknown key, a key of another project, a
 * read-only project or a deployment already journaled all end quietly
 * with false.
 */
final readonly class RecordDeployment
{
    public const string SHA = '/^[0-9a-f]{7,64}$/D';

    public function __construct(
        public int $codeRepositoryId,
        #[Assert\NotBlank]
        public string $issueKey,
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $environment,
        #[Assert\NotBlank]
        #[Assert\Regex(self::SHA)]
        public string $sha,
        #[Assert\Length(max: 500)]
        #[Assert\Regex('#^(https?://|$)#i')]
        public string $url = '',
    ) {
    }
}
