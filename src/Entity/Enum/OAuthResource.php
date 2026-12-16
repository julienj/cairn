<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * What an authorization was asked for (RFC 8707): the REST API or the MCP
 * server. Its tokens open that one only.
 */
enum OAuthResource: string
{
    case Api = 'api';
    case Mcp = 'mcp';

    public function path(): string
    {
        return '/'.$this->value;
    }

    /**
     * The resource a path of the instance is part of, null for a page.
     */
    public static function ofPath(string $path): ?self
    {
        foreach (self::cases() as $resource) {
            if ($path === $resource->path() || str_starts_with($path, $resource->path().'/')) {
                return $resource;
            }
        }

        return null;
    }
}
