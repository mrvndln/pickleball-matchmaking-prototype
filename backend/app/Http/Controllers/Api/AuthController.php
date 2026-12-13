<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', strtolower($data['email']))->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['The provided credentials are incorrect.']]);
        }

        $tenant = $user->tenants()->first();

        return $this->authenticatedResponse($user, $tenant);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user()->only(['id', 'name', 'email', 'is_platform_admin']),
            'tenants' => $this->userTenants($request->user()),
        ]);
    }

    private function authenticatedResponse(User $user, ?Tenant $tenant, int $status = 200): JsonResponse
    {
        return response()->json([
            'token' => $user->createToken('web', ['*'], now()->addHours(8))->plainTextToken,
            'user' => $user->only(['id', 'name', 'email', 'is_platform_admin']),
            'tenant' => $tenant?->only([
                'id',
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
            ]),
            'tenants' => $this->userTenants($user),
        ], $status);
    }

    private function userTenants(User $user)
    {
        return $user->tenants()->get([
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
        ])->map(function (Tenant $tenant) {
            $tenant->subscription_status = $tenant->effective_subscription_status;

            return $tenant;
        });
    }
}
