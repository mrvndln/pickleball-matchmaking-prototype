<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionPlanController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(SubscriptionPlan::query()->where('is_active', true)->orderBy('price')->get());
    }

    public function adminIndex(): JsonResponse
    {
        return response()->json(SubscriptionPlan::query()->withCount('tenants')->orderBy('price')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatedPlan($request);
        $data['is_active'] = $data['is_active'] ?? true;
        $plan = SubscriptionPlan::create($data);

        return response()->json(['plan' => $plan->loadCount('tenants')], 201);
    }

    public function update(Request $request, SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        $subscriptionPlan->update($this->validatedPlan($request));

        return response()->json(['plan' => $subscriptionPlan->fresh()->loadCount('tenants')]);
    }

    public function destroy(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        if ($subscriptionPlan->tenants()->exists()) {
            return response()->json([
                'message' => 'This plan is assigned to one or more clubs. Deactivate it instead of deleting it.',
            ], 409);
        }

        $subscriptionPlan->delete();

        return response()->json(['message' => 'Subscription plan deleted.']);
    }

    private function validatedPlan(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'interval' => ['required', Rule::in(['daily', 'weekly', 'monthly', 'yearly', 'custom'])],
            'interval_count' => ['required', 'integer', 'min:1', 'max:3650'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
