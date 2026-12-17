<?php

declare(strict_types=1);

namespace App\Entity;

use App\OAuth\OpaqueSecret;
use App\Repository\OAuthTokenRepository;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * The two tokens an application holds for an authorization at one time:
 * the access token that signs its requests for an hour, and the refresh
 * token it gets the next pair with. Refreshing rotates: the pair is
 * marked, opens nothing any more, and is kept until it expires so that
 * a refresh token shown twice is recognised. Only the SHA-256 of each is
 * kept.
 */
#[ORM\Entity(repositoryClass: OAuthTokenRepository::class)]
#[ORM\Table(name: 'oauth_token')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_token_access', columns: ['access_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_oauth_token_refresh', columns: ['refresh_hash'])]
class OAuthToken
{
    public const string ACCESS_LIFETIME = '+1 hour';

    /** From its last refresh: an authorization lasts as long as it is used. */
    public const string REFRESH_LIFETIME = '+30 days';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OAuthGrant $grant;

    #[ORM\Column(length: 64)]
    private string $accessHash;

    #[ORM\Column]
    private \DateTimeImmutable $accessExpiresAt;

    #[ORM\Column(length: 64)]
    private string $refreshHash;

    #[ORM\Column]
    private \DateTimeImmutable $refreshExpiresAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $rotatedAt = null;

    public function __construct(OAuthGrant $grant, #[\SensitiveParameter] string $access, #[\SensitiveParameter] string $refresh)
    {
        $now = now();
        $this->grant = $grant;
        $this->accessHash = OpaqueSecret::hash($access);
        $this->accessExpiresAt = $now->modify(self::ACCESS_LIFETIME);
        $this->refreshHash = OpaqueSecret::hash($refresh);
        $this->refreshExpiresAt = $now->modify(self::REFRESH_LIFETIME);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGrant(): OAuthGrant
    {
        return $this->grant;
    }

    public function getAccessExpiresAt(): \DateTimeImmutable
    {
        return $this->accessExpiresAt;
    }

    public function isRotated(): bool
    {
        return null !== $this->rotatedAt;
    }

    /**
     * Whether the access token still signs requests.
     */
    public function opens(\DateTimeImmutable $now): bool
    {
        return !$this->isRotated() && $this->accessExpiresAt > $now;
    }

    public function isRefreshExpired(\DateTimeImmutable $now): bool
    {
        return $this->refreshExpiresAt <= $now;
    }
}
