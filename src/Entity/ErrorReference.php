<?php

declare(strict_types=1);

namespace App\Entity;

use App\ErrorTracker\ErrorSnapshot;
use App\Repository\ErrorReferenceRepository;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * An error of an error tracker (Sentry, GlitchTip, Rustrak) that a person
 * attached to the issue, by its address. Cairn asks the tracker nothing:
 * the three share the shape `…/issues/<id>`, and a self-hosted one cannot
 * be told by its host. A current state, like a link: removing it deletes
 * the row and the journal keeps it. Internal users only.
 */
#[ORM\Entity(repositoryClass: ErrorReferenceRepository::class)]
#[ORM\Table(name: 'error_reference')]
#[ORM\UniqueConstraint(name: 'uniq_error_reference', columns: ['issue_id', 'url'])]
class ErrorReference
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Issue $issue;

    #[ORM\Column(length: 500)]
    private string $url;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $title;

    /** What the tracker said when it was last read: kept, never read again when the page is drawn. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $status = null;

    #[ORM\Column(nullable: true)]
    private ?int $eventCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $userCount = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $level = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $fetchedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Issue $issue, string $url, ?string $title, User $createdBy)
    {
        $this->issue = $issue;
        $this->url = $url;
        $this->title = $title;
        $this->createdBy = $createdBy;
        $this->createdAt = now();
    }

    /**
     * What the tracker said: it replaces what was read before, and gives
     * the error the title it lacked.
     */
    public function read(ErrorSnapshot $snapshot): void
    {
        $this->title ??= $snapshot->title;
        $this->status = $snapshot->status;
        $this->eventCount = $snapshot->eventCount;
        $this->userCount = $snapshot->userCount;
        $this->level = $snapshot->level;
        $this->lastSeenAt = $snapshot->lastSeenAt;
        $this->fetchedAt = now();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIssue(): Issue
    {
        return $this->issue;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    /** What stands for the error when it has no title: the host of the tracker. */
    public function getHost(): string
    {
        return (string) parse_url($this->url, \PHP_URL_HOST);
    }

    /** The number after `/issues/`, when the address has the shape the trackers share. */
    public function getExternalId(): ?string
    {
        return 1 === preg_match('~/issues/([^/?#]+)~', (string) parse_url($this->url, \PHP_URL_PATH), $matches) ? $matches[1] : null;
    }

    /** The title, or the host and the id of the error. */
    public function getLabel(): string
    {
        if (null !== $this->title && '' !== $this->title) {
            return $this->title;
        }
        $id = $this->getExternalId();

        return $this->getHost().(null === $id ? '' : ' · #'.$id);
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function getEventCount(): ?int
    {
        return $this->eventCount;
    }

    public function getUserCount(): ?int
    {
        return $this->userCount;
    }

    public function getLevel(): ?string
    {
        return $this->level;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getFetchedAt(): ?\DateTimeImmutable
    {
        return $this->fetchedAt;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
