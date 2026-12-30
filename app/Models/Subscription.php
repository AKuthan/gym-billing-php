<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $club_id
 * @property int $member_id
 * @property int $plan_id
 * @property SubscriptionStatus $status Change only through SubscriptionStateMachine
 * @property CarbonImmutable|null $trial_ends_at
 * @property CarbonImmutable|null $current_period_start Start of the last invoiced period
 * @property CarbonImmutable|null $current_period_end End (exclusive) of the last invoiced period
 * @property CarbonImmutable|null $next_billing_at Date the next cycle invoice is due
 * @property int $credit_amount Net credit carried to the next invoice, minor units
 * @property CarbonImmutable|null $paused_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Club $club
 * @property-read Member $member
 * @property-read Plan $plan
 */
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    protected $fillable = [
        'club_id', 'member_id', 'plan_id', 'status', 'trial_ends_at',
        'current_period_start', 'current_period_end', 'next_billing_at', 'credit_amount',
    ];

    protected $attributes = ['credit_amount' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'trial_ends_at' => 'immutable_date',
            'current_period_start' => 'immutable_date',
            'current_period_end' => 'immutable_date',
            'next_billing_at' => 'immutable_date',
            'credit_amount' => 'integer',
            'paused_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Club, $this> */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Subscriptions the billing run must invoice on the given date.
     *
     * @param  Builder<Subscription>  $query
     */
    public function scopeDueOn(Builder $query, CarbonImmutable $date): void
    {
        $query
            ->whereIn('status', SubscriptionStatus::billable())
            ->whereDate('next_billing_at', '<=', $date->toDateString());
    }

    public function credit(): Money
    {
        return new Money($this->credit_amount, $this->plan->currency);
    }
}
