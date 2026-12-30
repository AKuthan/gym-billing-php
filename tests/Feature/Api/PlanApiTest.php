<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Club;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PlanApiTest extends TestCase
{
    use RefreshDatabase;

    private Club $club;

    protected function setUp(): void
    {
        parent::setUp();

        $this->club = Club::factory()->create();
        Sanctum::actingAs($this->club);
    }

    public function test_it_creates_a_plan_in_the_clubs_currency(): void
    {
        $this->postJson('/api/v1/plans', [
            'name' => 'Premium Monthly',
            'price_amount' => 4900,
            'billing_interval' => 'monthly',
            'trial_days' => 7,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Premium Monthly')
            ->assertJsonPath('data.price', ['amount' => 4900, 'currency' => 'EUR', 'formatted' => '49.00 EUR'])
            ->assertJsonPath('data.billing_interval', 'monthly')
            ->assertJsonPath('data.trial_days', 7)
            ->assertJsonPath('data.is_active', true);

        self::assertSame($this->club->id, Plan::query()->sole()->club_id);
    }

    public function test_validation_errors_use_the_common_error_format(): void
    {
        $this->postJson('/api/v1/plans', [
            'name' => '',
            'price_amount' => 19.99,
            'currency' => 'GBP',
            'billing_interval' => 'weekly',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.message', 'The given data was invalid.')
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['name', 'price_amount', 'currency', 'billing_interval']]]);

        self::assertSame(0, Plan::query()->count());
    }

    public function test_it_lists_plans_with_pagination(): void
    {
        Plan::factory()->for($this->club)->count(3)->create();

        $this->getJson('/api/v1/plans?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonStructure(['data', 'links' => ['next'], 'meta' => ['current_page']]);

        $this->getJson('/api/v1/plans?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_page_size_is_capped(): void
    {
        $this->getJson('/api/v1/plans?per_page=5000')->assertOk()->assertJsonPath('meta.per_page', 100);
    }

    public function test_it_filters_by_active(): void
    {
        Plan::factory()->for($this->club)->create();
        $archived = Plan::factory()->for($this->club)->create(['is_active' => false]);

        $this->getJson('/api/v1/plans?active=0')->assertOk()->assertJsonPath('data.*.id', [$archived->id]);
    }

    public function test_it_shows_and_updates_a_plan(): void
    {
        $plan = Plan::factory()->for($this->club)->create();

        $this->getJson("/api/v1/plans/{$plan->id}")->assertOk()->assertJsonPath('data.id', $plan->id);

        $this->patchJson("/api/v1/plans/{$plan->id}", ['price_amount' => 3500])
            ->assertOk()
            ->assertJsonPath('data.price.amount', 3500);
    }

    public function test_currency_and_interval_cannot_be_changed(): void
    {
        $plan = Plan::factory()->for($this->club)->create();

        $this->patchJson("/api/v1/plans/{$plan->id}", ['currency' => 'USD', 'billing_interval' => 'yearly'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['currency', 'billing_interval']]]);
    }

    public function test_deleting_a_plan_archives_it(): void
    {
        $plan = Plan::factory()->for($this->club)->create();

        $this->deleteJson("/api/v1/plans/{$plan->id}")->assertNoContent();

        self::assertFalse($plan->refresh()->is_active);
    }

    public function test_unknown_ids_and_routes_use_the_common_error_format(): void
    {
        $this->getJson('/api/v1/plans/999999')
            ->assertStatus(404)
            ->assertExactJson(['error' => ['code' => 'not_found', 'message' => 'The requested resource was not found.']]);

        $this->getJson('/api/v1/does-not-exist')->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        $this->putJson('/api/v1/club')->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
    }
}
