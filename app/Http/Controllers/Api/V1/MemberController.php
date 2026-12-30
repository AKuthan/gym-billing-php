<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BillingRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMemberRequest;
use App\Http\Requests\UpdateMemberRequest;
use App\Http\Resources\MemberResource;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class MemberController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $members = $this->club($request)->members()
            ->when($request->filled('email'), fn ($query) => $query->where('email', $request->string('email')->toString()))
            ->orderBy('id')
            ->paginate($this->perPage($request));

        return MemberResource::collection($members);
    }

    public function store(StoreMemberRequest $request): JsonResponse
    {
        $member = $request->club()->members()->create($request->validated());

        return MemberResource::make($member)->response()->setStatusCode(201);
    }

    public function show(Member $member): MemberResource
    {
        Gate::authorize('view', $member);

        return MemberResource::make($member);
    }

    public function update(UpdateMemberRequest $request, Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        $member->update($request->validated());

        return MemberResource::make($member);
    }

    public function destroy(Member $member): Response
    {
        Gate::authorize('delete', $member);

        if ($member->subscriptions()->exists()) {
            throw new BillingRuleViolation('A member with subscriptions cannot be deleted; their billing history must be kept.');
        }

        $member->delete();

        return response()->noContent();
    }
}
