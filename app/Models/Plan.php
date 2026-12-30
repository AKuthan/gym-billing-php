<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\Currency;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $club_id
 * @property string $name
 * @property int $price_amount Net price per interval, minor units
 * @property Currency $currency
 * @property BillingInterval $billing_interval
 * @property int $trial_days
 * @property bool $is_active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Club $club
 */
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    protected $fillable = ['club_id', 'name', 'price_amount', 'currency', 'billing_interval', 'trial_days', 'is_active'];

    protected $attributes = ['trial_days' => 0, 'is_active' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_amount' => 'integer',
            'currency' => Currency::class,
            'billing_interval' => BillingInterval::class,
            'trial_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Club, $this> */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function price(): Money
    {
        return new Money($this->price_amount, $this->currency);
    }
}
