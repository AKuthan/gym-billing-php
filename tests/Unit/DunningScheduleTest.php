<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Payments\DunningSchedule;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DunningScheduleTest extends TestCase
{
    public function test_retries_are_counted_in_days_from_the_first_attempt(): void
    {
        $schedule = new DunningSchedule([1, 3, 7]);
        $first = CarbonImmutable::parse('2026-03-01 09:00:00');

        self::assertSame(4, $schedule->maxAttempts());
        self::assertSame('2026-03-02 09:00:00', $schedule->retryAt($first, 1)?->toDateTimeString());
        self::assertSame('2026-03-04 09:00:00', $schedule->retryAt($first, 2)?->toDateTimeString());
        self::assertSame('2026-03-08 09:00:00', $schedule->retryAt($first, 3)?->toDateTimeString());
        self::assertNull($schedule->retryAt($first, 4));
    }

    public function test_without_retry_days_the_first_failure_is_final(): void
    {
        $schedule = new DunningSchedule([]);

        self::assertSame(1, $schedule->maxAttempts());
        self::assertNull($schedule->retryAt(CarbonImmutable::parse('2026-03-01'), 1));
    }

    public function test_retry_days_must_increase(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DunningSchedule([3, 1]);
    }

    public function test_retry_days_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DunningSchedule([0, 1]);
    }
}
