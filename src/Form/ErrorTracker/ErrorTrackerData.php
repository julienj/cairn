<?php

declare(strict_types=1);

namespace App\Form\ErrorTracker;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * What the form declaring an error tracker collects: its address and the
 * API token. The controller turns it into AddErrorTracker, which keeps the
 * origin of the address.
 */
final class ErrorTrackerData
{
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    public ?string $address = null;

    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 500)]
    public ?string $token = null;
}
