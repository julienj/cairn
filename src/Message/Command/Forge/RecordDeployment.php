<?php

declare(strict_types=1);

namespace App\Message\Command\Forge;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * A linked repository was deployed to an environment, with a commit. No
 * actor: the forge acted. Handled by RecordDeploymentHandler, which
 * journals the deployment on each issue of the project mentioned by the
 * commits shipped since the previous deployment of the environment, and
 * returns those issues; the first deployment of an environment, a
 * deployment already seen, a read-only project or an answer the forge does
 * not give all end quietly with an empty list.
 */
final readonly class RecordDeployment
{
    /** The sha is kept, then sent to the forge as a revision: a commit, never the name of a branch. */
    public const string SHA = '/^[0-9a-f]{7,64}$/D';

    public function __construct(
        public int $codeRepositoryId,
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
