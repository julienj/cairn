<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ErrorTrackerRepository;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * An error tracker (Sentry, GlitchTip, Rustrak) a project reads the errors
 * attached to its issues from: its origin and the token Cairn calls its API
 * with. An address of another host is never fetched: the origin declared
 * here is the only place a request, and the token, goes to. Current state:
 * removing it leaves the errors attached, without what was read from it.
 */
#[ORM\Entity(repositoryClass: ErrorTrackerRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_error_tracker_project_origin', columns: ['project_id', 'origin'])]
class ErrorTracker
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Project $project;

    #[ORM\Column(length: 255)]
    private string $origin;

    /** Kept in clear, like the secret of a code repository: Cairn presents it to the tracker. Never shown. */
    #[ORM\Column(length: 500)]
    private string $token;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param string $origin an origin as normalise() gives it
     */
    public function __construct(Project $project, string $origin, #[\SensitiveParameter] string $token)
    {
        $this->project = $project;
        $this->origin = $origin;
        $this->token = $token;
        $this->createdAt = now();
    }

    /**
     * The origin of an address of the web, whatever its path, as a site of
     * the widget is declared: scheme, host and a port that is not the
     * default one. What is typed after it, or before the host, is dropped,
     * so that the address of an error may be pasted as it is.
     */
    public static function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return WidgetSite::normalise($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getOrigin(): string
    {
        return $this->origin;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
