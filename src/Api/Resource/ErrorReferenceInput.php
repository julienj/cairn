<?php

declare(strict_types=1);

namespace App\Api\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * What POST /issues/{key}/errors takes: the address of the error in its
 * tracker, `http` or `https`, and a title to read it by.
 */
final class ErrorReferenceInput
{
    /** Address of the page of the error in the tracker (Sentry, GlitchTip, Rustrak). */
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 500)]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: false, normalizer: 'trim')]
    public ?string $url = null;

    /** What the error says, to recognise it without opening the tracker. */
    #[Assert\Length(max: 255)]
    public ?string $title = null;
}
