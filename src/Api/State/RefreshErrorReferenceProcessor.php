<?php

declare(strict_types=1);

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Mapper\ErrorReferenceMapper;
use App\Api\Resource\ErrorReferenceResource;
use App\Message\Command\Issue\RefreshErrorReference;
use App\Security\Viewer;

/**
 * @implements ProcessorInterface<mixed, ErrorReferenceResource>
 */
final class RefreshErrorReferenceProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly CommandDispatcher $commands,
        private readonly Viewer $viewer,
        private readonly Lookup $lookup,
        private readonly ErrorReferenceMapper $errors,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ErrorReferenceResource
    {
        // Before the command, so that an error the viewer may not see is a 404.
        $error = $this->lookup->errorReference((int) $uriVariables['id']);
        $this->commands->dispatch(new RefreshErrorReference((int) $this->viewer->get()->getId(), (int) $error->getId()));

        return $this->errors->map($error);
    }
}
