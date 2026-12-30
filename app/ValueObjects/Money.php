<?php

declare(strict_types=1);

namespace App\ValueObjects;

use App\Enums\Currency;
use InvalidArgumentException;
use JsonSerializable;

/**
 * An amount of money in integer minor units (cents, kuruş) plus its currency.
 *
 * Floats never touch money in this code base: every calculation is integer
 * arithmetic and every division states its rounding rule.
 */
final readonly class Money implements JsonSerializable
{
    public function __construct(
        public int $amount,
        public Currency $currency,
    ) {}

    public static function of(int $amount, Currency|string $currency): self
    {
        return new self($amount, $currency instanceof Currency ? $currency : Currency::from($currency));
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount + $other->amount, $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount - $other->amount, $this->currency);
    }

    public function negated(): self
    {
        return new self(-$this->amount, $this->currency);
    }

    /**
     * Multiply by the fraction numerator/denominator, rounding half away from zero.
     *
     * Used for proration (remaining days / days in period) and tax (basis points / 10 000).
     */
    public function multipliedByRatio(int $numerator, int $denominator): self
    {
        if ($denominator <= 0) {
            throw new InvalidArgumentException('Denominator must be positive.');
        }

        if ($numerator < 0) {
            throw new InvalidArgumentException('Numerator must not be negative.');
        }

        $product = $this->amount * $numerator;
        $rounded = intdiv(2 * abs($product) + $denominator, 2 * $denominator);

        return new self($product < 0 ? -$rounded : $rounded, $this->currency);
    }

    /**
     * A percentage of this amount, expressed in basis points (2000 = 20 %).
     */
    public function basisPoints(int $basisPoints): self
    {
        return $this->multipliedByRatio($basisPoints, 10_000);
    }

    public function min(self $other): self
    {
        $this->assertSameCurrency($other);

        return $this->amount <= $other->amount ? $this : $other;
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->amount === $other->amount;
    }

    /**
     * Human readable form such as "-12.50 EUR". Built with integer maths only.
     */
    public function format(): string
    {
        $digits = $this->currency->minorUnitDigits();
        $divisor = 10 ** $digits;
        $absolute = abs($this->amount);

        return sprintf(
            '%s%d.%s %s',
            $this->amount < 0 ? '-' : '',
            intdiv($absolute, $divisor),
            str_pad((string) ($absolute % $divisor), $digits, '0', STR_PAD_LEFT),
            $this->currency->value,
        );
    }

    /**
     * @return array{amount: int, currency: string, formatted: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'amount' => $this->amount,
            'currency' => $this->currency->value,
            'formatted' => $this->format(),
        ];
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException(sprintf(
                'Currency mismatch: %s vs %s.',
                $this->currency->value,
                $other->currency->value,
            ));
        }
    }
}
