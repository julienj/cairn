<?php

declare(strict_types=1);

namespace App\Api\Mcp;

use ApiPlatform\Metadata\McpTool;
use App\Api\Mcp\State\LinkErrorProcessor;
use App\Api\Resource\ErrorReferenceResource;
use Symfony\Component\Validator\Constraints as Assert;

#[McpTool(
    name: 'link_error',
    description: 'Attaches to an issue an error of an error tracker (Sentry, GlitchTip, Rustrak) by the address of its page there, so that whoever reads the issue finds the logs. Read by internal users only, never by clients. Needs the right to attach errors. An address already attached is refused.',
    structuredContent: false,
    outputFormats: ['json' => ['application/json']],
    security: "is_granted('api.write')",
    validate: true,
    output: ErrorReferenceResource::class,
    processor: LinkErrorProcessor::class,
)]
final class LinkErrorTool
{
    /** Key of the issue, `MD-SPT-12`. */
    #[Assert\NotBlank]
    public string $key = '';

    /** Address of the page of the error in the tracker, `https://…/issues/1234`. */
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 500)]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: false, normalizer: 'trim')]
    public string $url = '';

    /** What the error says, to recognise it without opening the tracker; empty for none. */
    #[Assert\Length(max: 255)]
    public string $title = '';
}
