<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantMembership
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $request->route('tenant');
        $tenant = Tenant::query()->find($tenantId);

        if (! $tenant || ! $request->user()->tenants()->whereKey($tenant->id)->exists()) {
            return response()->json(['message' => 'Workspace not found.'], 404);
        }

        if (! in_array($tenant->effective_subscription_status, ['trial', 'active'], true)) {
            $status = $tenant->effective_subscription_status;

            return response()->json([
                'message' => match ($status) {
                    'expired' => 'This workspace subscription has expired. Choose a plan and contact your platform administrator to restore access.',
                    'pending' => 'Your subscription request is awaiting payment confirmation.',
                    default => 'This workspace is suspended. Contact your platform administrator.',
                },
                'subscription_status' => $status,
            ], 402);
        }

        $request->attributes->set('tenant', $tenant);

        return $next($request);
    }
}
