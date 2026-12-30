<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\Currency;
use App\ValueObjects\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function test_it_adds_and_subtracts_in_minor_units(): void
    {
        $price = Money::of(1999, 'EUR');

        self::assertSame(2499, $price->plus(Money::of(500, Currency::EUR))->amount);
        self::assertSame(-1, $price->minus(Money::of(2000, Currency::EUR))->amount);
        self::assertSame(-1999, $price->negated()->amount);
    }

    public function test_it_is_immutable(): void
    {
        $price = Money::of(1000, Currency::USD);
        $price->plus(Money::of(1, Currency::USD));

        self::assertSame(1000, $price->amount);
    }

    public function test_it_refuses_to_mix_currencies(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of(100, Currency::EUR)->plus(Money::of(100, Currency::TRY));
    }

    /**
     * @return iterable<string, array{int, int, int, int}>
     */
    public static function ratios(): iterable
    {
        yield 'exact' => [3000, 15, 30, 1500];
        yield 'rounds down below half' => [1000, 1, 3, 333];        // 333.33
        yield 'rounds up above half' => [1000, 2, 3, 667];          // 666.67
        yield 'rounds half up' => [1, 1, 2, 1];                     // 0.5
        yield 'negative rounds half away from zero' => [-1, 1, 2, -1];
        yield 'negative below half' => [-1000, 1, 3, -333];
        yield 'zero numerator' => [3000, 0, 31, 0];
        yield 'full ratio' => [3000, 31, 31, 3000];
    }

    #[DataProvider('ratios')]
    public function test_it_multiplies_by_a_ratio_with_half_up_rounding(int $amount, int $numerator, int $denominator, int $expected): void
    {
        self::assertSame($expected, Money::of($amount, Currency::EUR)->multipliedByRatio($numerator, $denominator)->amount);
    }

    public function test_ratio_needs_a_positive_denominator(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of(100, Currency::EUR)->multipliedByRatio(1, 0);
    }

    public function test_basis_points_calculate_vat(): void
    {
        self::assertSame(600, Money::of(3000, Currency::EUR)->basisPoints(2000)->amount);
        self::assertSame(310, Money::of(1549, Currency::EUR)->basisPoints(2000)->amount);   // 309.8
        self::assertSame(0, Money::of(3000, Currency::EUR)->basisPoints(0)->amount);
    }

    public function test_it_formats_without_floats(): void
    {
        self::assertSame('12.05 EUR', Money::of(1205, Currency::EUR)->format());
        self::assertSame('-0.50 USD', Money::of(-50, Currency::USD)->format());
        self::assertSame('1200.00 TRY', Money::of(120000, Currency::TRY)->format());
    }

    public function test_it_compares(): void
    {
        $ten = Money::of(1000, Currency::EUR);

        self::assertTrue($ten->equals(Money::of(1000, Currency::EUR)));
        self::assertFalse($ten->equals(Money::of(1000, Currency::USD)));
        self::assertTrue($ten->isPositive());
        self::assertTrue(Money::zero(Currency::EUR)->isZero());
        self::assertTrue($ten->negated()->isNegative());
        self::assertSame(500, $ten->min(Money::of(500, Currency::EUR))->amount);
    }

    public function test_it_serialises_to_json(): void
    {
        self::assertSame(
            ['amount' => 2900, 'currency' => 'EUR', 'formatted' => '29.00 EUR'],
            Money::of(2900, Currency::EUR)->jsonSerialize(),
        );
    }
}
