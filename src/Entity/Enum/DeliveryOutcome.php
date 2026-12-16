<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * How an attempt to deliver a webhook ended.
 */
enum DeliveryOutcome: string
{
    case Delivered = 'delivered';
    /** Refused or unreachable, and another attempt is queued. */
    case Retrying = 'retrying';
    /** Refused or unreachable on the last attempt: nothing more is tried. */
    case Failed = 'failed';
}
