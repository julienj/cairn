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
    ) {
    }
}
