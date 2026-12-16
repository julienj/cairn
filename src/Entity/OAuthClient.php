<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\OAuthClientOrigin;
use App\OAuth\OpaqueSecret;
use App\Repository\OAuthClientRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * An application that asks the users of the instance to let it call the
 * API in their name. One an administrator declared holds a secret, of
 * which only the SHA-256 is kept; one that registered itself, or whose
 * identifier is the address of its metadata document, is public and
 * proves itself with PKCE alone. Deleting it ends what was authorized to
 * it, which the database sees to.
 */
#[ORM\Entity(repositoryClass: OAuthClientRepository::class)]
#[ORM\Table(name: 'oauth_client')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_client_identifier', columns: ['identifier'])]
class OAuthClient
{
    public const string PREFIX = 'cairn_app_';
    public const int NAME_LENGTH = 120;
    public const int IDENTIFIER_LENGTH = 255;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: self::IDENTIFIER_LENGTH)]
    private string $identifier;

    #[ORM\Column(length: self::NAME_LENGTH)]
    private string $name;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $redirectUris;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $secretHash;

    #[ORM\Column(enumType: OAuthClientOrigin::class)]
    private OAuthClientOrigin $origin;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** When the metadata document was last read, for an application that has one. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $fetchedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    /**
     * @param list<string> $redirectUris
     */
    private function __construct(OAuthClientOrigin $origin, string $identifier, string $name, array $redirectUris, #[\SensitiveParameter] ?string $secret = null)
    {
        $this->origin = $origin;
        $this->identifier = $identifier;
        $this->name = self::clip($name);
        $this->redirectUris = array_values($redirectUris);
        $this->secretHash = null === $secret ? null : OpaqueSecret::hash($secret);
        $this->createdAt = now();
    }

    /**
     * @param list<string> $redirectUris
     * @param string       $secret       the secret the caller hands to the administrator, once
     */
    public static function declared(string $name, array $redirectUris, #[\SensitiveParameter] string $secret): self
    {
        return new self(OAuthClientOrigin::Admin, self::newIdentifier(), $name, $redirectUris, $secret);
    }

    /**
     * @param list<string> $redirectUris
     */
    public static function registered(string $name, array $redirectUris): self
    {
        return new self(OAuthClientOrigin::Registered, self::newIdentifier(), $name, $redirectUris);
    }

    /**
     * @param string       $url          the address of the document, which is the identifier
     * @param list<string> $redirectUris
     */
    public static function fromDocument(string $url, string $name, array $redirectUris): self
    {
        $client = new self(OAuthClientOrigin::Document, $url, $name, $redirectUris);
        $client->fetchedAt = $client->createdAt;

        return $client;
    }

    private static function newIdentifier(): string
    {
        return self::PREFIX.bin2hex(random_bytes(16));
    }

    private static function clip(string $name): string
    {
        return mb_substr(trim($name), 0, self::NAME_LENGTH);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function getOrigin(): OAuthClientOrigin
    {
        return $this->origin;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFetchedAt(): ?\DateTimeImmutable
    {
        return $this->fetchedAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    /**
     * Whether the application holds a secret, which it must then show to
     * get a token.
     */
    public function isConfidential(): bool
    {
        return null !== $this->secretHash;
    }

    public function holdsSecret(#[\SensitiveParameter] string $secret): bool
    {
        return null !== $this->secretHash && hash_equals($this->secretHash, OpaqueSecret::hash($secret));
    }

    public function rename(string $name): void
    {
        $this->name = self::clip($name);
    }

    /**
     * @param list<string> $redirectUris
     */
    public function redirectTo(array $redirectUris): void
    {
        $this->redirectUris = array_values($redirectUris);
    }

    /**
     * Takes what the metadata document says now.
     *
     * @param list<string> $redirectUris
     */
    public function readAgain(string $name, array $redirectUris): void
    {
        $this->rename($name);
        $this->redirectTo($redirectUris);
        $this->fetchedAt = now();
    }
}
