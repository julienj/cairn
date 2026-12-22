<?php

declare(strict_types=1);

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Mapper\ErrorReferenceMapper;
use App\Api\Resource\ErrorReferenceInput;
use App\Api\Resource\ErrorReferenceResource;
use App\Entity\ErrorReference;
use App\Message\Command\Issue\AddErrorReference;
use App\Security\Viewer;

/**
 * @implements ProcessorInterface<ErrorReferenceInput, ErrorReferenceResource>
 */
final class AddErrorReferenceProcessor implements ProcessorInterface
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
        \assert($data instanceof ErrorReferenceInput);
        // Before the command, so that an issue the viewer may not see is a 404.
        $issue = $this->lookup->issue((string) $uriVariables['key']);

        $error = $this->commands->dispatch(new AddErrorReference((int) $this->viewer->get()->getId(), $issue->getKey(), (string) $data->url, $data->title));
        \assert($error instanceof ErrorReference);

        return $this->errors->map($error);
    }
}
