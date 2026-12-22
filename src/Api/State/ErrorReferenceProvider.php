<?php

declare(strict_types=1);

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Mapper\ErrorReferenceMapper;
use App\Api\Resource\ErrorReferenceResource;

/**
 * The error a DELETE names.
 *
 * @implements ProviderInterface<ErrorReferenceResource>
 */
final class ErrorReferenceProvider implements ProviderInterface
{
    public function __construct(
        private readonly Lookup $lookup,
        private readonly ErrorReferenceMapper $errors,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ErrorReferenceResource
    {
        return $this->errors->map($this->lookup->errorReference((int) $uriVariables['id']));
    }
}
