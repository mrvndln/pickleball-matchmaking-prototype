<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenants = $request->user()->tenants()->get([
            'tenants.id',
            'name',
            'slug',
            'subscription_plan',
            'subscription_plan_id',
            'subscription_amount',
            'subscription_interval',
            'subscription_interval_count',
            'subscription_status',
            'trial_ends_at',
            'subscription_ends_at',
        ])->map(function ($tenant) {
            $tenant->subscription_status = $tenant->effective_subscription_status;

            return $tenant;
        });

        return response()->json($tenants);
    }

    public function requestSubscription(Request $request, Tenant $tenant): JsonResponse
    {
        $isOwner = $tenant->users()
            ->wherePivot('role', 'owner')
            ->where('users.id', $request->user()->id)
            ->exists();
        abort_unless($isOwner, 403, 'Only the club owner can request a subscription.');

        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
        ]);
        $plan = SubscriptionPlan::query()
            ->where('is_active', true)
            ->findOrFail($data['plan_id']);

        $tenant->update([
            'subscription_plan' => $plan->name,
            'subscription_plan_id' => $plan->id,
            'subscription_amount' => $plan->price,
            'subscription_interval' => $plan->interval,
            'subscription_interval_count' => $plan->interval_count,
            'subscription_status' => 'pending',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
        ]);

        return response()->json([
            'message' => 'Subscription request submitted. Contact Court Flow to arrange manual payment.',
            'tenant' => $tenant->fresh(),
        ], 202);
    }
}
