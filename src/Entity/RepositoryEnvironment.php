<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RepositoryEnvironmentRepository;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * The commit last deployed to an environment of a linked repository, which
 * is where the next deployment starts counting from: a deployment names
 * the commit it ships, not the issues, and these are what lies between the
 * two. Current state, like the link it hangs from: it goes with it.
 */
#[ORM\Entity(repositoryClass: RepositoryEnvironmentRepository::class)]
#[ORM\Table(name: 'repository_environment')]
#[ORM\UniqueConstraint(name: 'uniq_repository_environment', columns: ['code_repository_id', 'name'])]
class RepositoryEnvironment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CodeRepository $codeRepository;

    /** As the forge names it: `production`, `review/fix-export`. */
    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 64)]
    private string $sha;

    #[ORM\Column]
    private \DateTimeImmutable $deployedAt;

    public function __construct(CodeRepository $codeRepository, string $name, string $sha)
    {
        $this->codeRepository = $codeRepository;
        $this->name = $name;
        $this->sha = $sha;
        $this->deployedAt = now();
    }

    public function deploy(string $sha): void
    {
        $this->sha = $sha;
        $this->deployedAt = now();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCodeRepository(): CodeRepository
    {
        return $this->codeRepository;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSha(): string
    {
        return $this->sha;
    }

    public function getDeployedAt(): \DateTimeImmutable
    {
        return $this->deployedAt;
    }
}
