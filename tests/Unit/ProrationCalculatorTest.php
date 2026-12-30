<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\Currency;
use App\Services\Billing\ProrationCalculator;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProrationCalculatorTest extends TestCase
{
    /**
     * Period is always March 2026: [1 Mar, 1 Apr), 31 days.
     *
     * @return iterable<string, array{int, int, string, int, int, int, int}>
     */
    public static function planChanges(): iterable
    {
        //                                   old   new   change date   days left  credit  charge  net
        yield 'upgrade mid-month' => [3000, 6000, '2026-03-16', 16, 1548, 3097, 1549];
        yield 'downgrade mid-month' => [6000, 3000, '2026-03-16', 16, 3097, 1548, -1549];
        yield 'change on the first day' => [3000, 6000, '2026-03-01', 31, 3000, 6000, 3000];
        yield 'change on the last day' => [3000, 6000, '2026-03-31', 1, 97, 194, 97];
        yield 'change on the renewal date' => [3000, 6000, '2026-04-01', 0, 0, 0, 0];
        yield 'same price' => [3000, 3000, '2026-03-10', 22, 2129, 2129, 0];
        yield 'free to paid' => [0, 3100, '2026-03-11', 21, 0, 2100, 2100];
    }

    #[DataProvider('planChanges')]
    public function test_it_prorates_by_remaining_days(
        int $oldPrice,
        int $newPrice,
        string $changeDate,
        int $remainingDays,
        int $credit,
        int $charge,
        int $net,
    ): void {
        $proration = (new ProrationCalculator)->calculate(
            Money::of($oldPrice, Currency::EUR),
            Money::of($newPrice, Currency::EUR),
            CarbonImmutable::parse('2026-03-01'),
            CarbonImmutable::parse('2026-04-01'),
            CarbonImmutable::parse($changeDate),
        );

        self::assertSame(31, $proration->totalDays);
        self::assertSame($remainingDays, $proration->remainingDays);
        self::assertSame($credit, $proration->credit->amount);
        self::assertSame($charge, $proration->charge->amount);
        self::assertSame($net, $proration->net()->amount);
    }

    public function test_it_uses_the_real_length_of_a_yearly_period(): void
    {
        $proration = (new ProrationCalculator)->calculate(
            Money::of(36500, Currency::USD),
            Money::of(73000, Currency::USD),
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2027-01-01'),
            CarbonImmutable::parse('2026-12-02'),
        );

        self::assertSame(365, $proration->totalDays);
        self::assertSame(30, $proration->remainingDays);
        self::assertSame(3000, $proration->credit->amount);
        self::assertSame(6000, $proration->charge->amount);
    }

    public function test_the_time_of_day_does_not_matter(): void
    {
        $proration = (new ProrationCalculator)->calculate(
            Money::of(3000, Currency::EUR),
            Money::of(6000, Currency::EUR),
            CarbonImmutable::parse('2026-03-01'),
            CarbonImmutable::parse('2026-04-01'),
            CarbonImmutable::parse('2026-03-16 23:59:59'),
        );

        self::assertSame(16, $proration->remainingDays);
    }

    public function test_it_rejects_a_change_date_outside_the_period(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ProrationCalculator)->calculate(
            Money::of(3000, Currency::EUR),
            Money::of(6000, Currency::EUR),
            CarbonImmutable::parse('2026-03-01'),
            CarbonImmutable::parse('2026-04-01'),
            CarbonImmutable::parse('2026-04-02'),
        );
    }

    public function test_it_rejects_an_empty_period(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ProrationCalculator)->calculate(
            Money::of(3000, Currency::EUR),
            Money::of(6000, Currency::EUR),
            CarbonImmutable::parse('2026-03-01'),
            CarbonImmutable::parse('2026-03-01'),
            CarbonImmutable::parse('2026-03-01'),
        );
    }
}
