<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Club A holds the token; everything it tries to reach belongs to club B.
 */
final class CrossClubAccessTest extends TestCase
{
    use RefreshDatabase;

    private Club $clubA;

    private Plan $planB;

    private Member $memberB;

    private Subscription $subscriptionB;

    private Invoice $invoiceB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clubA = Club::factory()->create();

        $this->subscriptionB = Subscription::factory()->create();
        $this->planB = $this->subscriptionB->plan;
        $this->memberB = $this->subscriptionB->member;
        $this->invoiceB = Invoice::factory()->create(['subscription_id' => $this->subscriptionB->id]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignResources(): iterable
    {
        yield 'read a plan' => ['GET', 'plans/{plan}'];
        yield 'update a plan' => ['PATCH', 'plans/{plan}'];
        yield 'archive a plan' => ['DELETE', 'plans/{plan}'];
        yield 'read a member' => ['GET', 'members/{member}'];
        yield 'update a member' => ['PATCH', 'members/{member}'];
        yield 'delete a member' => ['DELETE', 'members/{member}'];
        yield 'read a subscription' => ['GET', 'subscriptions/{subscription}'];
        yield 'pause a subscription' => ['POST', 'subscriptions/{subscription}/pause'];
        yield 'resume a subscription' => ['POST', 'subscriptions/{subscription}/resume'];
        yield 'cancel a subscription' => ['POST', 'subscriptions/{subscription}/cancel'];
        yield 'read an invoice' => ['GET', 'invoices/{invoice}'];
        yield 'void an invoice' => ['POST', 'invoices/{invoice}/void'];
    }

    #[DataProvider('foreignResources')]
    public function test_another_clubs_resource_looks_like_it_does_not_exist(string $method, string $path): void
    {
        Sanctum::actingAs($this->clubA);

        $uri = '/api/v1/'.strtr($path, [
            '{plan}' => (string) $this->planB->id,
            '{member}' => (string) $this->memberB->id,
            '{subscription}' => (string) $this->subscriptionB->id,
            '{invoice}' => (string) $this->invoiceB->id,
        ]);

        $this->json($method, $uri, ['name' => 'Hijacked', 'first_name' => 'Hijacked'])
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'not_found');

        // And nothing was changed behind the 404.
        self::assertSame('Standard Monthly', $this->planB->refresh()->name);
        self::assertTrue($this->planB->is_active);
        self::assertNotSame('Hijacked', $this->memberB->refresh()->first_name);
        self::assertSame(SubscriptionStatus::Active, $this->subscriptionB->refresh()->status);
        self::assertSame(InvoiceStatus::Open, $this->invoiceB->refresh()->status);
    }

    public function test_changing_the_plan_of_another_clubs_subscription_is_denied(): void
    {
        Sanctum::actingAs($this->clubA);
        $ownPlan = Plan::factory()->for($this->clubA)->create();

        $this->postJson("/api/v1/subscriptions/{$this->subscriptionB->id}/change-plan", ['plan_id' => $ownPlan->id])
            ->assertStatus(404);

        self::assertSame($this->planB->id, $this->subscriptionB->refresh()->plan_id);
    }

    public function test_lists_only_contain_the_callers_own_records(): void
    {
        Sanctum::actingAs($this->clubA);

        $ownSubscription = Subscription::factory()->create(['club_id' => $this->clubA->id]);
        $ownInvoice = Invoice::factory()->create(['subscription_id' => $ownSubscription->id]);

        $this->getJson('/api/v1/plans')->assertOk()->assertJsonPath('data.*.id', [$ownSubscription->plan_id]);
        $this->getJson('/api/v1/members')->assertOk()->assertJsonPath('data.*.id', [$ownSubscription->member_id]);
        $this->getJson('/api/v1/subscriptions')->assertOk()->assertJsonPath('data.*.id', [$ownSubscription->id]);
        $this->getJson('/api/v1/invoices')->assertOk()->assertJsonPath('data.*.id', [$ownInvoice->id]);
    }

    public function test_filtering_a_list_by_another_clubs_ids_returns_nothing(): void
    {
        Sanctum::actingAs($this->clubA);

        $this->getJson('/api/v1/invoices?subscription_id='.$this->subscriptionB->id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/subscriptions?member_id='.$this->memberB->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_subscription_cannot_be_created_with_another_clubs_member_or_plan(): void
    {
        Sanctum::actingAs($this->clubA);

        $ownMember = Member::factory()->for($this->clubA)->create();
        $ownPlan = Plan::factory()->for($this->clubA)->create();

        $this->postJson('/api/v1/subscriptions', ['member_id' => $this->memberB->id, 'plan_id' => $ownPlan->id])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['member_id']]]);

        $this->postJson('/api/v1/subscriptions', ['member_id' => $ownMember->id, 'plan_id' => $this->planB->id])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['plan_id']]]);

        self::assertSame(1, Subscription::query()->count());
    }

    public function test_a_subscription_cannot_be_moved_to_another_clubs_plan(): void
    {
        Sanctum::actingAs($this->clubA);
        $ownSubscription = Subscription::factory()->create(['club_id' => $this->clubA->id]);

        $this->postJson("/api/v1/subscriptions/{$ownSubscription->id}/change-plan", ['plan_id' => $this->planB->id])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['plan_id']]]);
    }

    public function test_a_real_token_identifies_its_club(): void
    {
        $clubB = $this->subscriptionB->club;

        $tokenA = $this->clubA->createToken('test')->plainTextToken;
        $tokenB = $clubB->createToken('test')->plainTextToken;

        $this->withToken($tokenA)->getJson('/api/v1/club')->assertOk()->assertJsonPath('data.id', $this->clubA->id);

        $this->app->make('auth')->forgetGuards();

        $this->withToken($tokenB)->getJson('/api/v1/club')->assertOk()->assertJsonPath('data.id', $clubB->id);
        $this->withToken($tokenB)->getJson('/api/v1/plans/'.$this->planB->id)->assertOk();
    }

    public function test_requests_without_a_valid_token_are_rejected(): void
    {
        $this->getJson('/api/v1/plans')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');

        // Also for a client that does not send "Accept: application/json".
        $this->get('/api/v1/plans')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');

        $this->withToken('not-a-token')->getJson('/api/v1/plans')
            ->assertStatus(401)
            ->assertExactJson(['error' => ['code' => 'unauthenticated', 'message' => 'A valid API token is required.']]);
    }
}
