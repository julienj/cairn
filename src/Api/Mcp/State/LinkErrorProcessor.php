<?php

declare(strict_types=1);

namespace App\Api\Mcp\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Mcp\LinkErrorTool;
use App\Api\Resource\ErrorReferenceInput;
use App\Api\Resource\ErrorReferenceResource;
use App\Api\State\AddErrorReferenceProcessor as RestProcessor;

/**
 * @implements ProcessorInterface<LinkErrorTool, ErrorReferenceResource>
 */
final class LinkErrorProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly RestProcessor $rest,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ErrorReferenceResource
    {
        \assert($data instanceof LinkErrorTool);

        $input = new ErrorReferenceInput();
        $input->url = $data->url;
        // Assistants fill unused arguments with empty strings: that is no title.
        $input->title = '' === trim($data->title) ? null : $data->title;

        return $this->rest->process($input, $operation, ['key' => $data->key]);
    }
}
