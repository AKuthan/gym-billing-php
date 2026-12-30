<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Club;
use App\Models\Member;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class MemberApiTest extends TestCase
{
    use RefreshDatabase;

    private Club $club;

    protected function setUp(): void
    {
        parent::setUp();

        $this->club = Club::factory()->create();
        Sanctum::actingAs($this->club);
    }

    public function test_it_creates_a_member_and_never_returns_the_payment_token(): void
    {
        $this->postJson('/api/v1/members', [
            'first_name' => 'Deniz',
            'last_name' => 'Example',
            'email' => 'deniz@example.test',
            'payment_method_token' => 'pm_fake_success',
        ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'deniz@example.test')
            ->assertJsonPath('data.has_payment_method', true)
            ->assertJsonMissingPath('data.payment_method_token');

        self::assertSame($this->club->id, Member::query()->sole()->club_id);
    }

    public function test_an_email_is_unique_inside_a_club_but_not_across_clubs(): void
    {
        Member::factory()->create(['email' => 'shared@example.test']);                    // another club
        Member::factory()->for($this->club)->create(['email' => 'taken@example.test']);

        $member = ['first_name' => 'A', 'last_name' => 'B'];

        $this->postJson('/api/v1/members', [...$member, 'email' => 'shared@example.test'])->assertCreated();
        $this->postJson('/api/v1/members', [...$member, 'email' => 'taken@example.test'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['email']]]);
    }

    public function test_it_updates_a_member(): void
    {
        $member = Member::factory()->for($this->club)->create();

        $this->patchJson("/api/v1/members/{$member->id}", ['last_name' => 'Renamed', 'email' => $member->email])
            ->assertOk()
            ->assertJsonPath('data.last_name', 'Renamed');
    }

    public function test_it_lists_and_filters_members(): void
    {
        Member::factory()->for($this->club)->count(2)->create();
        $wanted = Member::factory()->for($this->club)->create(['email' => 'wanted@example.test']);

        $this->getJson('/api/v1/members')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/members?email=wanted@example.test')->assertOk()->assertJsonPath('data.*.id', [$wanted->id]);
    }

    public function test_a_member_without_subscriptions_can_be_deleted(): void
    {
        $member = Member::factory()->for($this->club)->create();

        $this->deleteJson("/api/v1/members/{$member->id}")->assertNoContent();

        self::assertSame(0, Member::query()->count());
    }

    public function test_a_member_with_billing_history_cannot_be_deleted(): void
    {
        $subscription = Subscription::factory()->create(['club_id' => $this->club->id]);

        $this->deleteJson("/api/v1/members/{$subscription->member_id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'billing_rule_violation');

        self::assertSame(1, Member::query()->count());
    }
}
