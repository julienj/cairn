<?php

declare(strict_types=1);

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Mapper\ErrorReferenceMapper;
use App\Api\Resource\ErrorReferenceResource;
use App\Message\Query\Issue\ListErrorReferences;
use App\Message\QueryBus;
use App\Security\Viewer;

/**
 * @implements ProviderInterface<ErrorReferenceResource>
 */
final class ErrorReferenceCollectionProvider implements ProviderInterface
{
    public function __construct(
        private readonly QueryBus $queries,
        private readonly Viewer $viewer,
        private readonly Lookup $lookup,
        private readonly ErrorReferenceMapper $errors,
    ) {
    }

    /**
     * @return list<ErrorReferenceResource>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $issue = $this->lookup->issue((string) $uriVariables['key']);

        return array_map(
            $this->errors->map(...),
            $this->queries->ask(new ListErrorReferences($this->viewer->get(), $issue)),
        );
    }
}
