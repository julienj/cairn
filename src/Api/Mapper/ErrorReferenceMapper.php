<?php

declare(strict_types=1);

namespace App\Api\Mapper;

use App\Api\Resource\ErrorReferenceResource;
use App\Entity\ErrorReference;

final class ErrorReferenceMapper
{
    public function map(ErrorReference $error): ErrorReferenceResource
    {
        return new ErrorReferenceResource(
            id: (int) $error->getId(),
            issue: $error->getIssue()->getKey(),
            url: $error->getUrl(),
            title: $error->getTitle(),
            createdAt: $error->getCreatedAt(),
            status: $error->getStatus(),
            eventCount: $error->getEventCount(),
            userCount: $error->getUserCount(),
            level: $error->getLevel(),
            lastSeenAt: $error->getLastSeenAt(),
            fetchedAt: $error->getFetchedAt(),
        );
    }
}
