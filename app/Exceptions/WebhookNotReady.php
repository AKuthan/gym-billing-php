<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The event refers to something we have not committed yet (the gateway was
 * faster than our own transaction). The queue retries the job with backoff.
 */
final class WebhookNotReady extends RuntimeException {}
