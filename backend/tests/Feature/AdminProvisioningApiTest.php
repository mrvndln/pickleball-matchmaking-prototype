<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\SubscriptionTransaction;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminProvisioningApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_api_requests_return_json_without_a_login_route(): void
    {
        $this->get('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_platform_admin_creates_a_club_with_a_seven_day_trial(): void
    {
        $headers = $this->platformAdminHeaders();
        $response = $this->postJson('/api/v1/admin/tenants', [
            'workspace_name' => 'Northside Pickleball',
            'owner_name' => 'Club Owner',
            'owner_email' => 'OWNER@example.test',
            'owner_password' => 'a-strong-initial-password',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_days' => 7,
        ], $headers)->assertCreated()
            ->assertJsonPath('tenant.name', 'Northside Pickleball')
            ->assertJsonPath('tenant.slug', 'northside-pickleball')
            ->assertJsonPath('tenant.owner_email', 'owner@example.test')
            ->assertJsonPath('tenant.subscription_status', 'trial')
            ->assertJsonPath('tenant.subscription_plan', 'Free Trial');

        $tenant = Tenant::findOrFail($response->json('tenant.id'));
        $this->assertTrue(now()->addDays(6)->lt($tenant->trial_ends_at));
        $this->assertTrue(now()->addDays(8)->gt($tenant->trial_ends_at));
        $this->assertDatabaseHas('tenant_user', [
            'tenant_id' => $tenant->id,
            'role' => 'owner',
        ]);

        $login = $this->postJson('/api/v1/login', [
            'email' => 'owner@example.test',
            'password' => 'a-strong-initial-password',
        ])->assertOk()
            ->assertJsonPath('user.is_platform_admin', false)
            ->assertJsonPath('tenants.0.subscription_status', 'trial');
        $this->assertNotEmpty($login->json('token'));
        $this->assertArrayNotHasKey('password', $response->json('tenant'));
    }

    public function test_non_admin_cannot_provision_clubs(): void
    {
        $user = User::factory()->create();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];

        $this->getJson('/api/v1/admin/tenants', $headers)->assertForbidden();
        $this->postJson('/api/v1/admin/tenants', [], $headers)->assertForbidden();
        $tenant = Tenant::create([
            'name' => 'Protected Club',
            'slug' => 'protected-club',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);
        $this->deleteJson("/api/v1/admin/tenants/{$tenant->id}", [], $headers)->assertForbidden();
    }

    public function test_expired_trial_is_reported_and_denied_access_to_workspace_routes(): void
    {
        $owner = User::factory()->create();
        $tenant = Tenant::create([
            'name' => 'Expired Club',
            'slug' => 'expired-club',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subSecond(),
        ]);
        $tenant->users()->attach($owner, ['role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('test')->plainTextToken];

        $this->getJson('/api/v1/me', $headers)
            ->assertOk()
            ->assertJsonPath('tenants.0.subscription_status', 'expired');
        $this->getJson("/api/v1/tenants/{$tenant->id}/sessions", $headers)
            ->assertStatus(402)
            ->assertJsonPath('subscription_status', 'expired');
    }

    public function test_platform_admin_can_change_plan_and_restart_a_trial(): void
    {
        $owner = User::factory()->create();
        $tenant = Tenant::create([
            'name' => 'Community Club',
            'slug' => 'community-club',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);
        $tenant->users()->attach($owner, ['role' => 'owner']);

        $response = $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'subscription_plan' => 'Club Annual',
            'subscription_status' => 'active',
        ], $this->platformAdminHeaders())->assertOk()
            ->assertJsonPath('tenant.subscription_plan', 'Club Annual')
            ->assertJsonPath('tenant.subscription_status', 'active')
            ->assertJsonPath('tenant.trial_ends_at', null);

        $this->assertSame('active', $tenant->fresh()->effective_subscription_status);
        $this->assertNull($response->json('tenant.trial_ends_at'));
    }

    public function test_updating_the_plan_does_not_extend_an_existing_trial(): void
    {
        $owner = User::factory()->create();
        $trialEndsAt = now()->addDays(3);
        $tenant = Tenant::create([
            'name' => 'Trial Club',
            'slug' => 'trial-club',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => $trialEndsAt,
        ]);
        $tenant->users()->attach($owner, ['role' => 'owner']);

        $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'subscription_plan' => 'Trial Plus',
            'subscription_status' => 'trial',
        ], $this->platformAdminHeaders())->assertOk()
            ->assertJsonPath('tenant.subscription_plan', 'Trial Plus');

        $this->assertSame(
            $trialEndsAt->format('Y-m-d H:i:s'),
            $tenant->fresh()->trial_ends_at->format('Y-m-d H:i:s'),
        );
    }

    public function test_platform_admin_can_manage_club_owner_details_and_reset_password(): void
    {
        $owner = User::factory()->create(['name' => 'Old Owner', 'email' => 'old-owner@example.test']);
        $tenant = Tenant::create([
            'name' => 'Managed Club',
            'slug' => 'managed-club',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(4),
        ]);
        $tenant->users()->attach($owner, ['role' => 'owner']);
        $ownerToken = $owner->createToken('web')->plainTextToken;

        $response = $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'owner_name' => 'New Owner',
            'owner_email' => 'NEW-OWNER@example.test',
            'owner_password' => 'a-new-secure-password',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
        ], $this->platformAdminHeaders())->assertOk();
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'name' => 'New Owner', 'email' => 'new-owner@example.test']);
        $response->assertJsonPath('tenant.owner_name', 'New Owner')
            ->assertJsonPath('tenant.owner_email', 'new-owner@example.test');
        $this->assertSame(0, $owner->tokens()->count());
        $this->assertTrue(Hash::check('a-new-secure-password', $owner->fresh()->password));
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$ownerToken])->assertUnauthorized();
        $this->postJson('/api/v1/login', [
            'email' => 'new-owner@example.test',
            'password' => 'a-new-secure-password',
        ])->assertOk();
    }

    public function test_platform_admin_can_delete_a_club_and_only_removes_unshared_owner_accounts(): void
    {
        $sharedOwner = User::factory()->create();
        $token = $sharedOwner->createToken('web');
        $tenant = Tenant::create([
            'name' => 'Club to Delete',
            'slug' => 'club-to-delete',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);
        $tenant->users()->attach($sharedOwner, ['role' => 'owner']);

        $otherTenant = Tenant::create([
            'name' => 'Other Club',
            'slug' => 'other-club',
            'subscription_plan' => 'Club Annual',
            'subscription_status' => 'active',
        ]);
        $otherTenant->users()->attach($sharedOwner, ['role' => 'owner']);

        $this->deleteJson("/api/v1/admin/tenants/{$tenant->id}", [], $this->platformAdminHeaders())
            ->assertOk()
            ->assertJsonPath('message', 'Club and its workspace data were deleted.');

        $this->assertDatabaseMissing('tenants', ['id' => $tenant->id]);
        $this->assertDatabaseMissing('tenant_user', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('users', ['id' => $sharedOwner->id]);
        $this->assertDatabaseHas('tenant_user', ['tenant_id' => $otherTenant->id, 'user_id' => $sharedOwner->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_deleting_a_club_removes_an_owner_account_with_no_other_clubs(): void
    {
        $owner = User::factory()->create();
        $tenant = Tenant::create([
            'name' => 'Single Club',
            'slug' => 'single-club',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);
        $tenant->users()->attach($owner, ['role' => 'owner']);
        $owner->createToken('web');

        $this->deleteJson("/api/v1/admin/tenants/{$tenant->id}", [], $this->platformAdminHeaders())->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $owner->id]);
    }

    public function test_platform_admin_can_manage_priced_subscription_plans(): void
    {
        $headers = $this->platformAdminHeaders();
        $plan = $this->postJson('/api/v1/admin/subscription-plans', [
            'name' => 'Monthly Club',
            'price' => 1299.50,
            'interval' => 'monthly',
            'interval_count' => 1,
        ], $headers)->assertCreated()
            ->assertJsonPath('plan.name', 'Monthly Club')
            ->assertJsonPath('plan.interval', 'monthly')
            ->assertJsonPath('plan.is_active', true)
            ->json('plan');

        $this->getJson('/api/v1/subscription-plans', $headers)
            ->assertOk()
            ->assertJsonFragment(['id' => $plan['id'], 'name' => 'Monthly Club']);

        $this->patchJson("/api/v1/admin/subscription-plans/{$plan['id']}", [
            'name' => 'Annual Club',
            'price' => 12000,
            'interval' => 'yearly',
            'interval_count' => 1,
            'is_active' => false,
        ], $headers)->assertOk()->assertJsonPath('plan.name', 'Annual Club');

        $this->getJson('/api/v1/subscription-plans', $headers)->assertJsonMissing(['name' => 'Annual Club']);
    }

    public function test_club_owner_can_request_a_plan_and_admin_activates_manual_subscription(): void
    {
        $owner = User::factory()->create();
        $tenant = Tenant::create([
            'name' => 'Plan Request Club',
            'slug' => 'plan-request-club',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);
        $tenant->users()->attach($owner, ['role' => 'owner']);
        $member = User::factory()->create();
        $tenant->users()->attach($member, ['role' => 'member']);
        $plan = SubscriptionPlan::create([
            'name' => 'Weekly',
            'price' => 400,
            'interval' => 'weekly',
            'interval_count' => 2,
            'is_active' => true,
        ]);
        $memberHeaders = ['Authorization' => 'Bearer '.$member->createToken('member')->plainTextToken];
        $this->postJson("/api/v1/tenants/{$tenant->id}/subscription-request", ['plan_id' => $plan->id], $memberHeaders)
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('owner')->plainTextToken];

        $this->postJson("/api/v1/tenants/{$tenant->id}/subscription-request", ['plan_id' => $plan->id], $headers)
            ->assertAccepted()
            ->assertJsonPath('tenant.subscription_status', 'pending');

        $this->getJson("/api/v1/tenants/{$tenant->id}/sessions", $headers)
            ->assertStatus(402)
            ->assertJsonPath('subscription_status', 'pending');

        $this->app['auth']->forgetGuards();
        $adminHeaders = $this->platformAdminHeaders();
        $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'subscription_plan' => $plan->name,
            'subscription_plan_id' => null,
            'subscription_status' => 'active',
        ], $adminHeaders)->assertUnprocessable()
            ->assertJsonValidationErrors('subscription_plan_id');

        $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'subscription_plan' => $plan->name,
            'subscription_plan_id' => $plan->id,
            'subscription_status' => 'active',
        ], $adminHeaders)->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_amount', 'payment_date', 'payment_method']);

        $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'subscription_plan' => $plan->name,
            'subscription_plan_id' => $plan->id,
            'subscription_status' => 'active',
            'payment_amount' => 450,
            'payment_date' => '2026-12-10T02:05',
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'TRANSFER-123',
        ], $adminHeaders)->assertOk()
            ->assertJsonPath('tenant.subscription_status', 'active')
            ->assertJsonPath('tenant.subscription_amount', '450.00')
            ->assertJsonPath('tenant.subscription_interval', 'weekly');

        $this->assertTrue($tenant->fresh()->subscription_ends_at->between(now()->addDays(13), now()->addDays(15)));
        $this->assertDatabaseHas('subscription_transactions', [
            'tenant_id' => $tenant->id,
            'club_name' => 'Plan Request Club',
            'plan_name' => 'Weekly',
            'amount' => '450.00',
            'payment_method' => 'bank_transfer',
            'reference' => 'TRANSFER-123',
            'paid_at' => '2026-12-10 02:05:00',
            'payment_time_recorded' => true,
        ]);
        SubscriptionTransaction::query()
            ->where('tenant_id', $tenant->id)
            ->update(['payment_time_recorded' => false]);
        $periodEnd = $tenant->fresh()->subscription_ends_at->format('Y-m-d H:i:s');
        $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'subscription_plan' => $plan->name,
            'subscription_plan_id' => $plan->id,
            'subscription_status' => 'active',
            'record_payment' => false,
        ], $adminHeaders)->assertOk();
        $this->assertDatabaseCount('subscription_transactions', 1);
        $this->assertSame($periodEnd, $tenant->fresh()->subscription_ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('450.00', $tenant->fresh()->subscription_amount);

        $renewalStartsAt = $tenant->fresh()->subscription_ends_at;
        $this->patchJson("/api/v1/admin/tenants/{$tenant->id}", [
            'subscription_plan' => $plan->name,
            'subscription_plan_id' => $plan->id,
            'subscription_status' => 'active',
            'record_payment' => true,
            'payment_amount' => 450,
            'payment_date' => '2026-12-10T02:10',
            'payment_method' => 'cash',
        ], $adminHeaders)->assertOk();
        $renewedTenant = $tenant->fresh();
        $this->assertSame(
            $renewalStartsAt->copy()->addWeeks(2)->format('Y-m-d H:i:s'),
            $renewedTenant->subscription_ends_at->format('Y-m-d H:i:s'),
        );
        $this->assertDatabaseHas('subscription_transactions', [
            'tenant_id' => $tenant->id,
            'amount' => '450.00',
            'payment_method' => 'cash',
            'period_starts_at' => $renewalStartsAt->format('Y-m-d H:i:s'),
            'period_ends_at' => $renewedTenant->subscription_ends_at->format('Y-m-d H:i:s'),
        ]);

        $reportQuery = http_build_query([
            'from' => '2026-12-10',
            'to' => '2026-12-10',
            'status' => 'active',
            'plan_id' => $plan->id,
            'search' => 'TRANSFER-123',
        ]);
        $this->getJson("/api/v1/admin/transactions?{$reportQuery}", $adminHeaders)
            ->assertOk()
            ->assertJsonPath('summary.transaction_count', 1)
            ->assertJsonPath('summary.revenue', '450.00')
            ->assertJsonPath('by_plan.0.plan_name', 'Weekly')
            ->assertJsonPath('transactions.data.0.current_subscription_status', 'active')
            ->assertJsonPath('transactions.data.0.paid_at', '2026-12-10T02:05:00.000000Z')
            ->assertJsonPath('transactions.data.0.payment_time_recorded', true);
        $export = $this->get("/api/v1/admin/transactions/export?{$reportQuery}", $adminHeaders)
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('TRANSFER-123', $export->streamedContent());
        $this->assertStringContainsString('2026-12-10 02:05:00', $export->streamedContent());
    }

    public function test_assigned_subscription_plan_cannot_be_deleted(): void
    {
        $tenant = Tenant::create([
            'name' => 'Assigned Plan Club',
            'slug' => 'assigned-plan-club',
            'subscription_plan' => 'Monthly',
            'subscription_status' => 'active',
        ]);
        $plan = SubscriptionPlan::create([
            'name' => 'Monthly',
            'price' => 1000,
            'interval' => 'monthly',
            'interval_count' => 1,
            'is_active' => true,
        ]);
        $tenant->update(['subscription_plan_id' => $plan->id]);

        $this->deleteJson("/api/v1/admin/subscription-plans/{$plan->id}", [], $this->platformAdminHeaders())
            ->assertStatus(409);
    }

    private function platformAdminHeaders(): array
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);

        return ['Authorization' => 'Bearer '.$admin->createToken('test')->plainTextToken];
    }
}
