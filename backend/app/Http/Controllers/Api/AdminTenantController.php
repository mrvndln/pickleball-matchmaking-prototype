<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionTransaction;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminTenantController extends Controller
{
    public function index(): JsonResponse
    {
        $tenants = Tenant::query()
            ->with(['users' => fn ($query) => $query->wherePivot('role', 'owner')->select('users.id', 'name', 'email')])
            ->latest()
            ->get()
            ->map(fn (Tenant $tenant) => $this->tenantData($tenant));

        return response()->json($tenants);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['owner_email' => strtolower((string) $request->input('owner_email'))]);
        $data = $request->validate([
            'workspace_name' => ['required', 'string', 'max:120'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:12', 'max:255'],
            'subscription_plan' => ['required', 'string', 'max:80'],
            'subscription_status' => ['required', 'in:trial,active,suspended'],
            'trial_days' => ['required_if:subscription_status,trial', 'nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $tenant = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['owner_name'],
                'email' => $data['owner_email'],
                'password' => $data['owner_password'],
            ]);

            $baseSlug = Str::slug($data['workspace_name']) ?: 'club';
            $slug = $baseSlug;
            $suffix = 2;
            while (Tenant::where('slug', $slug)->exists()) {
                $slug = "{$baseSlug}-{$suffix}";
                $suffix++;
            }

            $tenant = Tenant::create([
                'name' => $data['workspace_name'],
                'slug' => $slug,
                'subscription_plan' => $data['subscription_plan'],
                'subscription_status' => $data['subscription_status'],
                'trial_ends_at' => $data['subscription_status'] === 'trial'
                    ? now()->addDays((int) $data['trial_days'])
                    : null,
            ]);
            $tenant->users()->attach($user, ['role' => 'owner']);

            return $tenant->load(['users' => fn ($query) => $query->wherePivot('role', 'owner')->select('users.id', 'name', 'email')]);
        });

        return response()->json(['tenant' => $this->tenantData($tenant)], 201);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        if ($request->has('owner_email')) {
            $request->merge(['owner_email' => strtolower((string) $request->input('owner_email'))]);
        }
        $owner = $tenant->users()->wherePivot('role', 'owner')->firstOrFail();
        $requestedPlanId = $request->input('subscription_plan_id', $tenant->subscription_plan_id);
        $hasPricedPlan = $requestedPlanId && SubscriptionPlan::query()->whereKey($requestedPlanId)->exists();
        $recordsPayment = $request->input('subscription_status') === 'active'
            && ($tenant->effective_subscription_status !== 'active' || $request->boolean('record_payment'))
            && $hasPricedPlan;
        $data = $request->validate([
            'subscription_plan' => ['required', 'string', 'max:80'],
            'subscription_plan_id' => ['sometimes', 'nullable', 'integer', 'exists:subscription_plans,id'],
            'subscription_status' => ['required', 'in:trial,active,pending,suspended'],
            'trial_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:365'],
            'owner_name' => ['sometimes', 'required', 'string', 'max:120'],
            'owner_email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($owner->id),
            ],
            'owner_password' => ['sometimes', 'required', 'string', 'min:12', 'max:255'],
            'payment_amount' => [$recordsPayment ? 'required' : 'sometimes', 'numeric', 'min:0', 'max:99999999.99'],
            'payment_date' => [$recordsPayment ? 'required' : 'sometimes', 'date_format:Y-m-d\TH:i'],
            'payment_method' => [$recordsPayment ? 'required' : 'sometimes', Rule::in(['cash', 'bank_transfer', 'e_wallet', 'other'])],
            'payment_reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'record_payment' => ['sometimes', 'boolean'],
        ]);

        $selectedPlan = array_key_exists('subscription_plan_id', $data)
            ? SubscriptionPlan::query()->find($data['subscription_plan_id'])
            : $tenant->subscriptionPlan;
        if ($data['subscription_status'] === 'active' && $tenant->subscription_status === 'pending' && ! $selectedPlan) {
            throw ValidationException::withMessages([
                'subscription_plan_id' => ['Choose a priced subscription plan before activating this pending request.'],
            ]);
        }
        $trialEndsAt = null;
        if ($data['subscription_status'] === 'trial') {
            if (array_key_exists('trial_days', $data)) {
                $trialEndsAt = now()->addDays((int) $data['trial_days']);
            } elseif ($tenant->subscription_status === 'trial' && $tenant->trial_ends_at?->isFuture()) {
                $trialEndsAt = $tenant->trial_ends_at;
            } else {
                throw ValidationException::withMessages([
                    'trial_days' => ['Choose a trial duration when starting or renewing a trial.'],
                ]);
            }
        }

        DB::transaction(function () use ($tenant, $owner, $data, $trialEndsAt, $selectedPlan, $request) {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->id);
            $recordsPayment = $data['subscription_status'] === 'active'
                && ($tenant->effective_subscription_status !== 'active' || $request->boolean('record_payment'))
                && $selectedPlan !== null;
            $periodStartsAt = now();
            if ($recordsPayment
                && $tenant->effective_subscription_status === 'active'
                && $selectedPlan->id === $tenant->subscription_plan_id
                && $tenant->subscription_ends_at?->isFuture()) {
                $periodStartsAt = $tenant->subscription_ends_at->copy();
            }
            $subscriptionData = [
                'subscription_plan' => $data['subscription_plan'],
                'subscription_status' => $data['subscription_status'],
                'trial_ends_at' => $trialEndsAt,
            ];
            if ($selectedPlan) {
                $subscriptionData += [
                    'subscription_plan_id' => $selectedPlan->id,
                    'subscription_interval' => $selectedPlan->interval,
                    'subscription_interval_count' => $selectedPlan->interval_count,
                ];
                if ($tenant->effective_subscription_status !== 'active'
                    || $selectedPlan->id !== $tenant->subscription_plan_id
                    || ! $tenant->subscription_amount) {
                    $subscriptionData['subscription_amount'] = $selectedPlan->price;
                }
            } elseif (array_key_exists('subscription_plan_id', $data)) {
                $subscriptionData += [
                    'subscription_plan_id' => null,
                    'subscription_amount' => null,
                    'subscription_interval' => null,
                    'subscription_interval_count' => null,
                ];
            }

            if ($data['subscription_status'] === 'active' && $selectedPlan
                && ($tenant->effective_subscription_status !== 'active'
                    || $recordsPayment
                    || $selectedPlan->id !== $tenant->subscription_plan_id
                    || ! $tenant->subscription_ends_at)) {
                $subscriptionData['subscription_ends_at'] = $this->periodEnd($selectedPlan, $periodStartsAt);
            } elseif ($data['subscription_status'] !== 'active') {
                $subscriptionData['subscription_ends_at'] = null;
            }
            if ($recordsPayment) {
                $subscriptionData['subscription_amount'] = $data['payment_amount'];
            }

            $tenant->update($subscriptionData);

            $ownerData = [];
            foreach ([
                'owner_name' => 'name',
                'owner_email' => 'email',
                'owner_password' => 'password',
            ] as $requestField => $userAttribute) {
                if (array_key_exists($requestField, $data)) {
                    $ownerData[$userAttribute] = $data[$requestField];
                }
            }

            if ($ownerData) {
                $owner->update($ownerData);
                if (array_key_exists('password', $ownerData)) {
                    $owner->tokens()->delete();
                }
            }

            if ($recordsPayment) {
                SubscriptionTransaction::create([
                    'tenant_id' => $tenant->id,
                    'subscription_plan_id' => $selectedPlan->id,
                    'confirmed_by' => $request->user()->id,
                    'club_name' => $tenant->name,
                    'owner_email' => $data['owner_email'] ?? $owner->email,
                    'plan_name' => $selectedPlan->name,
                    'amount' => $data['payment_amount'],
                    'currency' => 'PHP',
                    'payment_method' => $data['payment_method'],
                    'reference' => $data['payment_reference'] ?? null,
                    'paid_at' => Carbon::createFromFormat('Y-m-d\TH:i', $data['payment_date']),
                    'payment_time_recorded' => true,
                    'period_starts_at' => $periodStartsAt,
                    'period_ends_at' => $tenant->subscription_ends_at,
                ]);
            }
        });

        return response()->json(['tenant' => $this->tenantData($tenant->fresh()->load([
            'users' => fn ($query) => $query->wherePivot('role', 'owner')->select('users.id', 'name', 'email'),
        ]))]);
    }

    public function destroy(Tenant $tenant): JsonResponse
    {
        DB::transaction(function () use ($tenant) {
            $memberIds = $tenant->users()->pluck('users.id');
            $tenant->delete();

            User::query()
                ->whereIn('id', $memberIds)
                ->where('is_platform_admin', false)
                ->get()
                ->each(function (User $user) {
                    if (! $user->tenants()->exists()) {
                        $user->tokens()->delete();
                        $user->delete();
                    }
                });
        });

        return response()->json(['message' => 'Club and its workspace data were deleted.']);
    }

    private function tenantData(Tenant $tenant): array
    {
        $owner = $tenant->users->first();

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'owner_name' => $owner?->name,
            'owner_email' => $owner?->email,
            'subscription_plan' => $tenant->subscription_plan,
            'subscription_plan_id' => $tenant->subscription_plan_id,
            'subscription_amount' => $tenant->subscription_amount,
            'subscription_interval' => $tenant->subscription_interval,
            'subscription_interval_count' => $tenant->subscription_interval_count,
            'subscription_status' => $tenant->effective_subscription_status,
            'trial_ends_at' => $tenant->trial_ends_at,
            'subscription_ends_at' => $tenant->subscription_ends_at,
        ];
    }

    private function periodEnd(SubscriptionPlan $plan, ?Carbon $periodStartsAt = null): Carbon
    {
        $periodStartsAt = $periodStartsAt?->copy() ?? now();

        return match ($plan->interval) {
            'daily' => $periodStartsAt->addDays($plan->interval_count),
            'weekly' => $periodStartsAt->addWeeks($plan->interval_count),
            'monthly' => $periodStartsAt->addMonths($plan->interval_count),
            'yearly' => $periodStartsAt->addYears($plan->interval_count),
            'custom' => $periodStartsAt->addDays($plan->interval_count),
        };
    }
}
