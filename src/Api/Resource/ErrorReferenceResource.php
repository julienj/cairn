<?php

declare(strict_types=1);

namespace App\Api\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use App\Api\State\AddErrorReferenceProcessor;
use App\Api\State\ErrorReferenceCollectionProvider;
use App\Api\State\ErrorReferenceProvider;
use App\Api\State\RefreshErrorReferenceProcessor;
use App\Api\State\RemoveErrorReferenceProcessor;

/**
 * An error of an error tracker (Sentry, GlitchTip, Rustrak) attached to an
 * issue, by its address. For internal users: an external user's token is
 * refused by the API altogether.
 */
#[ApiResource(
    shortName: 'ErrorReference',
    operations: [
        new GetCollection(
            uriTemplate: '/issues/{key}/errors',
            uriVariables: ['key' => new Link(fromClass: IssueResource::class)],
            description: 'The errors attached to the issue, the latest first.',
            paginationEnabled: false,
            provider: ErrorReferenceCollectionProvider::class,
        ),
        new Post(
            uriTemplate: '/issues/{key}/errors',
            uriVariables: ['key' => new Link(fromClass: IssueResource::class)],
            description: 'Attaches an error by the address of its page in the tracker. Needs the right to attach errors.',
            input: ErrorReferenceInput::class,
            read: false,
            processor: AddErrorReferenceProcessor::class,
        ),
        new Post(
            uriTemplate: '/errors/{id}/refresh',
            status: 200,
            description: 'Reads the error again from its tracker, which the project must declare, and answers with what it said.',
            input: false,
            read: false,
            deserialize: false,
            processor: RefreshErrorReferenceProcessor::class,
            name: 'error_reference_refresh',
        ),
        new Delete(uriTemplate: '/errors/{id}', provider: ErrorReferenceProvider::class, processor: RemoveErrorReferenceProcessor::class),
    ],
)]
final readonly class ErrorReferenceResource
{
    public function __construct(
        #[ApiProperty(identifier: true)]
        public int $id,
        /** Key of the issue it is attached to. */
        public string $issue,
        /** Address of the error in the tracker. */
        public string $url,
        /** The title given when it was attached, if any. */
        public ?string $title,
        public \DateTimeImmutable $createdAt,
        /** What the tracker said when it was last read, null for each thing it did not say, or when it was never read. */
        public ?string $status = null,
        public ?int $eventCount = null,
        public ?int $userCount = null,
        public ?string $level = null,
        public ?\DateTimeImmutable $lastSeenAt = null,
        public ?\DateTimeImmutable $fetchedAt = null,
    ) {
    }
}
