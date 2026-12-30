<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * When failed payments are retried: a list of day offsets counted from the
 * first attempt, by default 1, 3 and 7. With three retries an invoice gets at
 * most four attempts before it is given up.
 */
final readonly class DunningSchedule
{
    /** @var list<int> */
    private array $retryDays;

    /**
     * @param  array<array-key, int>  $retryDays
     */
    public function __construct(array $retryDays)
    {
        $retryDays = array_values($retryDays);

        foreach ($retryDays as $index => $days) {
            if ($days <= ($retryDays[$index - 1] ?? 0)) {
                throw new InvalidArgumentException('Dunning retry days must be positive and strictly increasing.');
            }
        }

        $this->retryDays = $retryDays;
    }

    public function maxAttempts(): int
    {
        return count($this->retryDays) + 1;
    }

    /**
     * When to retry after the given attempt failed, or null if that was the last one.
     */
    public function retryAt(CarbonImmutable $firstAttemptAt, int $failedAttemptNumber): ?CarbonImmutable
    {
        $days = $this->retryDays[$failedAttemptNumber - 1] ?? null;

        return $days === null ? null : $firstAttemptAt->addDays($days);
    }
}
