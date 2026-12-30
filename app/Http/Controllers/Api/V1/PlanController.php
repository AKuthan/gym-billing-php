<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePlanRequest;
use App\Http\Requests\UpdatePlanRequest;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class PlanController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $plans = $this->club($request)->plans()
            ->when($request->has('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->orderBy('id')
            ->paginate($this->perPage($request));

        return PlanResource::collection($plans);
    }

    public function store(StorePlanRequest $request): JsonResponse
    {
        $club = $request->club();

        $plan = $club->plans()->create([
            'currency' => $club->currency,
            ...$request->validated(),
        ]);

        return PlanResource::make($plan)->response()->setStatusCode(201);
    }

    public function show(Plan $plan): PlanResource
    {
        Gate::authorize('view', $plan);

        return PlanResource::make($plan);
    }

    public function update(UpdatePlanRequest $request, Plan $plan): PlanResource
    {
        Gate::authorize('update', $plan);

        // A new price applies from the next invoice on; issued invoices never change.
        $plan->update($request->validated());

        return PlanResource::make($plan);
    }

    /** Plans are archived, not deleted: invoices and subscriptions still point at them. */
    public function destroy(Plan $plan): Response
    {
        Gate::authorize('delete', $plan);

        $plan->update(['is_active' => false]);

        return response()->noContent();
    }
}
