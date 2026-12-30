<?php

declare(strict_types=1);

namespace App\Enums;

enum WebhookEventStatus: string
{
    /** Stored, waiting for the queue worker. */
    case Received = 'received';
    /** Applied to the payment it refers to. */
    case Processed = 'processed';
    /** Valid but had nothing to change (stale, duplicate outcome or unknown type). */
    case Ignored = 'ignored';
    /** Could not be applied; see the error column. */
    case Failed = 'failed';
}
