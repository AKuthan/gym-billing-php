<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Subscriptions\CancelSubscription;
use App\Actions\Subscriptions\ChangeSubscriptionPlan;
use App\Actions\Subscriptions\CreateSubscription;
use App\Actions\Subscriptions\PauseSubscription;
use App\Actions\Subscriptions\ResumeSubscription;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChangePlanRequest;
use App\Http\Requests\StoreSubscriptionRequest;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class SubscriptionController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $status = SubscriptionStatus::tryFrom($request->string('status')->toString());

        $subscriptions = $this->club($request)->subscriptions()
            ->with('plan')
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->orderBy('id')
            ->paginate($this->perPage($request));

        return SubscriptionResource::collection($subscriptions);
    }

    public function store(StoreSubscriptionRequest $request, CreateSubscription $createSubscription): JsonResponse
    {
        $club = $request->club();

        $subscription = $createSubscription->handle(
            member: Member::query()->whereBelongsTo($club)->findOrFail($request->integer('member_id')),
            plan: Plan::query()->whereBelongsTo($club)->findOrFail($request->integer('plan_id')),
            startsOn: $request->filled('starts_on')
                ? CarbonImmutable::parse($request->string('starts_on')->toString())
                : CarbonImmutable::today(),
        );

        return SubscriptionResource::make($subscription->load('plan'))->response()->setStatusCode(201);
    }

    public function show(Subscription $subscription): SubscriptionResource
    {
        Gate::authorize('view', $subscription);

        return SubscriptionResource::make($subscription->load(['plan', 'member']));
    }

    public function changePlan(ChangePlanRequest $request, Subscription $subscription, ChangeSubscriptionPlan $changePlan): JsonResponse
    {
        Gate::authorize('update', $subscription);

        $result = $changePlan->handle(
            subscriptionId: $subscription->id,
            newPlanId: $request->integer('plan_id'),
            on: CarbonImmutable::today(),
            idempotencyKey: $request->idempotencyKey(),
        );

        return new JsonResponse([
            'data' => [
                'subscription' => SubscriptionResource::make($result->subscription->load('plan')),
                // null when the change produced a credit instead of a charge.
                'invoice' => $result->invoice === null
                    ? null
                    : InvoiceResource::make($result->invoice->refresh()->load('lines')),
            ],
        ]);
    }

    public function pause(Subscription $subscription, PauseSubscription $pauseSubscription): SubscriptionResource
    {
        Gate::authorize('update', $subscription);

        return SubscriptionResource::make($pauseSubscription->handle($subscription->id)->load('plan'));
    }

    public function resume(Subscription $subscription, ResumeSubscription $resumeSubscription): SubscriptionResource
    {
        Gate::authorize('update', $subscription);

        return SubscriptionResource::make($resumeSubscription->handle($subscription->id)->load('plan'));
    }

    public function cancel(Subscription $subscription, CancelSubscription $cancelSubscription): SubscriptionResource
    {
        Gate::authorize('update', $subscription);

        return SubscriptionResource::make($cancelSubscription->handle($subscription->id)->load('plan'));
    }
}
