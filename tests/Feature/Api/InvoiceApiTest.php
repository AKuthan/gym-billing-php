<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Actions\Subscriptions\CreateSubscription;
use App\Enums\InvoiceStatus;
use App\Gateways\FakeOutcome;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class InvoiceApiTest extends TestCase
{
    use RefreshDatabase;

    private Club $club;

    protected function setUp(): void
    {
        parent::setUp();

        $this->club = Club::factory()->create();
        Sanctum::actingAs($this->club);
    }

    public function test_it_shows_an_invoice_with_its_lines_and_payment_attempts(): void
    {
        $invoice = $this->invoiceFor(FakeOutcome::Success);

        $this->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.number', 'INV-000001')
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.billing_reason', 'subscription_cycle')
            ->assertJsonPath('data.subtotal', ['amount' => 3000, 'currency' => 'EUR', 'formatted' => '30.00 EUR'])
            ->assertJsonPath('data.tax.amount', 600)
            ->assertJsonPath('data.total.amount', 3600)
            ->assertJsonPath('data.tax_rate_bps', 2000)
            ->assertJsonPath('data.lines.*.type', ['subscription', 'tax'])
            ->assertJsonPath('data.lines.*.amount', [3000, 600])
            ->assertJsonPath('data.payment.status', 'succeeded')
            ->assertJsonPath('data.payment.attempts.*.status', ['succeeded']);
    }

    public function test_a_failing_invoice_shows_where_dunning_stands(): void
    {
        $invoice = $this->invoiceFor(FakeOutcome::InsufficientFunds);

        $this->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.attempt_count', 1)
            ->assertJsonPath('data.next_attempt_at', '2026-03-02T09:00:00+00:00')
            ->assertJsonPath('data.payment.attempts.0.failure_code', 'insufficient_funds');
    }

    public function test_it_lists_invoices_newest_first_and_filters_by_status(): void
    {
        $paid = $this->invoiceFor(FakeOutcome::Success);
        $open = $this->invoiceFor(FakeOutcome::CardDeclined);

        $this->getJson('/api/v1/invoices')->assertOk()->assertJsonPath('data.*.id', [$open->id, $paid->id]);
        $this->getJson('/api/v1/invoices?status=open')->assertOk()->assertJsonPath('data.*.id', [$open->id]);
        $this->getJson('/api/v1/invoices?member_id='.$paid->member_id)->assertOk()->assertJsonPath('data.*.id', [$paid->id]);
    }

    public function test_an_open_invoice_can_be_voided(): void
    {
        $invoice = $this->invoiceFor(FakeOutcome::CardDeclined);

        $this->postJson("/api/v1/invoices/{$invoice->id}/void")
            ->assertOk()
            ->assertJsonPath('data.status', 'void')
            ->assertJsonPath('data.next_attempt_at', null);
    }

    public function test_a_paid_invoice_cannot_be_voided(): void
    {
        $invoice = $this->invoiceFor(FakeOutcome::Success);

        $this->postJson("/api/v1/invoices/{$invoice->id}/void")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'illegal_state_transition');

        self::assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
    }

    private function invoiceFor(FakeOutcome $memberPays): Invoice
    {
        $member = Member::factory()->for($this->club)->paying($memberPays)->create();
        $plan = Plan::factory()->for($this->club)->create();

        $subscription = $this->app->make(CreateSubscription::class)->handle($member, $plan, CarbonImmutable::today());

        return Invoice::query()->where('subscription_id', $subscription->id)->sole();
    }
}
