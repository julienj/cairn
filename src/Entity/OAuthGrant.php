<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Repository\OAuthGrantRepository;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * What a user authorized an application to do in their name, once: read,
 * or read and write, on the REST API or on the MCP server. Its tokens
 * hang from it, so deleting it is revoking it; it goes with its user and
 * with its application, which the database sees to.
 */
#[ORM\Entity(repositoryClass: OAuthGrantRepository::class)]
#[ORM\Table(name: 'oauth_grant')]
#[ORM\Index(name: 'idx_oauth_grant_user', columns: ['user_id'])]
class OAuthGrant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OAuthClient $client;

    #[ORM\Column(enumType: ApiTokenScope::class)]
    private ApiTokenScope $scope;

    #[ORM\Column(enumType: OAuthResource::class)]
    private OAuthResource $resource;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(User $user, OAuthClient $client, ApiTokenScope $scope, OAuthResource $resource)
    {
        $this->user = $user;
        $this->client = $client;
        $this->scope = $scope;
        $this->resource = $resource;
        $this->createdAt = now();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function getScope(): ApiTokenScope
    {
        return $this->scope;
    }

    public function getResource(): OAuthResource
    {
        return $this->resource;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }
}
