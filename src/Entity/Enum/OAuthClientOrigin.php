<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * Where an application comes from: declared by an administrator, with a
 * secret; registered by itself (RFC 7591); or read from the document its
 * identifier is the address of (Client ID Metadata Document). Only the
 * first is vouched for by somebody of the instance.
 */
enum OAuthClientOrigin: string
{
    case Admin = 'admin';
    case Registered = 'registered';
    case Document = 'document';
}
