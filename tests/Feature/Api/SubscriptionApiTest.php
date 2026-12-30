<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Gateways\FakeOutcome;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class SubscriptionApiTest extends TestCase
{
    use RefreshDatabase;

    private Club $club;

    private Member $member;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->club = Club::factory()->create();
        $this->member = Member::factory()->for($this->club)->create();
        $this->plan = Plan::factory()->for($this->club)->create();

        Sanctum::actingAs($this->club);
    }

    public function test_creating_a_subscription_invoices_and_charges_the_first_period(): void
    {
        $this->subscribe()
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.current_period_start', '2026-03-01')
            ->assertJsonPath('data.current_period_end', '2026-04-01')
            ->assertJsonPath('data.next_billing_at', '2026-04-01')
            ->assertJsonPath('data.plan.id', $this->plan->id);

        $invoice = Invoice::query()->sole();

        self::assertSame(InvoiceStatus::Paid, $invoice->status);
        self::assertSame(3600, $invoice->total_amount);
    }

    public function test_a_plan_with_trial_days_starts_trialing_without_an_invoice(): void
    {
        $trial = Plan::factory()->for($this->club)->withTrial(14)->create();

        $this->subscribe($trial)
            ->assertCreated()
            ->assertJsonPath('data.status', 'trialing')
            ->assertJsonPath('data.trial_ends_at', '2026-03-15')
            ->assertJsonPath('data.next_billing_at', '2026-03-15');

        self::assertSame(0, Invoice::query()->count());
    }

    public function test_a_future_start_date_is_billed_when_it_arrives(): void
    {
        $this->subscribe(startsOn: '2026-03-10')->assertCreated()->assertJsonPath('data.next_billing_at', '2026-03-10');
        self::assertSame(0, Invoice::query()->count());

        $this->travelTo(CarbonImmutable::parse('2026-03-10 09:00:00'));
        $this->command('billing:run')->assertSuccessful();

        self::assertSame('2026-03-10', Invoice::query()->sole()->period_start->toDateString());
    }

    public function test_a_start_date_in_the_past_is_rejected(): void
    {
        $this->subscribe(startsOn: '2026-02-28')
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['starts_on']]]);
    }

    public function test_an_archived_plan_cannot_be_subscribed_to(): void
    {
        $archived = Plan::factory()->for($this->club)->create(['is_active' => false]);

        $this->subscribe($archived)->assertStatus(409)->assertJsonPath('error.code', 'billing_rule_violation');
    }

    public function test_it_lists_shows_and_filters_subscriptions(): void
    {
        $id = $this->subscribe()->json('data.id');
        Subscription::factory()->status(SubscriptionStatus::Paused)->create(['club_id' => $this->club->id]);

        $this->getJson('/api/v1/subscriptions')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/subscriptions?status=active')->assertOk()->assertJsonPath('data.*.id', [$id]);
        $this->getJson("/api/v1/subscriptions/{$id}")
            ->assertOk()
            ->assertJsonPath('data.member.id', $this->member->id)
            ->assertJsonPath('data.credit.amount', 0);
    }

    public function test_pause_resume_and_cancel_walk_through_the_state_machine(): void
    {
        $id = $this->subscribe()->json('data.id');

        $this->postJson("/api/v1/subscriptions/{$id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->postJson("/api/v1/subscriptions/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson("/api/v1/subscriptions/{$id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.next_billing_at', null);
    }

    /**
     * @return iterable<string, array{SubscriptionStatus, string}>
     */
    public static function illegalActions(): iterable
    {
        yield 'resume an active subscription' => [SubscriptionStatus::Active, 'resume'];
        yield 'resume a past due subscription' => [SubscriptionStatus::PastDue, 'resume'];
        yield 'resume a cancelled subscription' => [SubscriptionStatus::Cancelled, 'resume'];
        yield 'pause a paused subscription' => [SubscriptionStatus::Paused, 'pause'];
        yield 'pause a trial' => [SubscriptionStatus::Trialing, 'pause'];
        yield 'pause a past due subscription' => [SubscriptionStatus::PastDue, 'pause'];
        yield 'pause a cancelled subscription' => [SubscriptionStatus::Cancelled, 'pause'];
        yield 'cancel twice' => [SubscriptionStatus::Cancelled, 'cancel'];
    }

    #[DataProvider('illegalActions')]
    public function test_an_illegal_state_transition_is_a_409(SubscriptionStatus $status, string $action): void
    {
        $subscription = Subscription::factory()->status($status)->create(['club_id' => $this->club->id]);

        $this->postJson("/api/v1/subscriptions/{$subscription->id}/{$action}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'illegal_state_transition');

        self::assertSame($status, $subscription->refresh()->status);
    }

    public function test_a_paused_subscription_is_not_billed_and_resumes_billing_from_today(): void
    {
        $id = $this->subscribe()->json('data.id');
        $this->postJson("/api/v1/subscriptions/{$id}/pause")->assertOk();

        $this->travelTo(CarbonImmutable::parse('2026-04-20 09:00:00'));
        $this->command('billing:run')->assertSuccessful();
        self::assertSame(1, Invoice::query()->count());

        $this->postJson("/api/v1/subscriptions/{$id}/resume")->assertOk()->assertJsonPath('data.next_billing_at', '2026-04-20');
        $this->command('billing:run')->assertSuccessful();

        self::assertSame('2026-04-20', Invoice::query()->orderByDesc('id')->firstOrFail()->period_start->toDateString());
    }

    public function test_cancelling_voids_unpaid_invoices(): void
    {
        $this->member->update(['payment_method_token' => FakeOutcome::CardDeclined->token()]);
        $id = $this->subscribe()->json('data.id');

        self::assertSame(InvoiceStatus::Open, Invoice::query()->sole()->status);

        $this->postJson("/api/v1/subscriptions/{$id}/cancel")->assertOk();

        $invoice = Invoice::query()->sole();
        self::assertSame(InvoiceStatus::Void, $invoice->status);
        self::assertNull($invoice->next_attempt_at);
    }

    public function test_changing_plan_returns_the_proration_invoice(): void
    {
        $premium = Plan::factory()->for($this->club)->create(['name' => 'Premium', 'price_amount' => 6000]);
        $id = $this->subscribe()->json('data.id');

        $this->travelTo(CarbonImmutable::parse('2026-03-16 09:00:00'));

        $this->postJson("/api/v1/subscriptions/{$id}/change-plan", ['plan_id' => $premium->id], ['Idempotency-Key' => 'abc'])
            ->assertOk()
            ->assertJsonPath('data.subscription.plan_id', $premium->id)
            ->assertJsonPath('data.invoice.billing_reason', 'plan_change')
            ->assertJsonPath('data.invoice.subtotal.amount', 1549)
            ->assertJsonPath('data.invoice.total.amount', 1859)
            ->assertJsonPath('data.invoice.lines.*.amount', [-1548, 3097, 310]);

        // Same key again: same invoice, nothing new.
        $this->postJson("/api/v1/subscriptions/{$id}/change-plan", ['plan_id' => $premium->id], ['Idempotency-Key' => 'abc'])
            ->assertOk()
            ->assertJsonPath('data.invoice.total.amount', 1859);

        self::assertSame(2, Invoice::query()->count());
    }

    public function test_a_downgrade_returns_the_credit_instead_of_an_invoice(): void
    {
        $cheaper = Plan::factory()->for($this->club)->create(['price_amount' => 1500]);
        $id = $this->subscribe()->json('data.id');

        $this->travelTo(CarbonImmutable::parse('2026-03-16 09:00:00'));

        $this->postJson("/api/v1/subscriptions/{$id}/change-plan", ['plan_id' => $cheaper->id])
            ->assertOk()
            ->assertJsonPath('data.invoice', null)
            ->assertJsonPath('data.subscription.credit.amount', 774);   // 1548 - 774
    }

    /**
     * @return TestResponse<Response>
     */
    private function subscribe(?Plan $plan = null, ?string $startsOn = null): TestResponse
    {
        return $this->postJson('/api/v1/subscriptions', array_filter([
            'member_id' => $this->member->id,
            'plan_id' => ($plan ?? $this->plan)->id,
            'starts_on' => $startsOn,
        ]));
    }
}
