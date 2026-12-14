<?php

namespace Tests\Feature;

use App\Models\GameMatch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantMatchApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_and_self_service_tenant_creation_are_disabled(): void
    {
        $this->postJson('/api/v1/register', [])->assertNotFound();
        $this->postJson('/api/v1/tenants', [], ['Authorization' => 'Bearer invalid'])->assertMethodNotAllowed();
    }

    public function test_tenant_members_can_manage_sessions_players_scores_and_public_display(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Saturday Open Play'], $headers)
            ->assertCreated()
            ->json();

        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/players", [
                'name' => "Player {$index}",
            ], $headers)->assertCreated();
        }

        $match = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/generate", [], $headers)
            ->assertCreated()
            ->assertJsonCount(1, 'matches')
            ->json('matches.0');
        $matchUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$match['id']}";

        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk()->assertJsonPath('status', 'ongoing');
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)
            ->assertOk()->assertJsonPath('score_a', 1);
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => -1], $headers)
            ->assertOk()->assertJsonPath('score_a', 0);
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => -1], $headers)->assertUnprocessable();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_b', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$matchUrl}/end", [], $headers)->assertUnprocessable();

        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk()
            ->assertJsonPath('match.status', 'completed')
            ->assertJsonPath('match.score_a', 2)
            ->assertJsonPath('match.score_b', 1);
        $this->assertIsInt($ended->json('match.duration_seconds'));
        $this->assertGreaterThanOrEqual(0, $ended->json('match.duration_seconds'));

        $this->assertDatabaseCount('score_events', 5);
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('session.name', 'Saturday Open Play')
            ->assertJsonPath('last_result.id', $ended->json('match.id'));
    }

    public function test_restarting_a_session_completes_it_and_creates_the_next_session(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Saturday Open Play'], $headers)
            ->assertCreated()
            ->json();
        $this->patchJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}", [
            'format' => 'open_play',
        ], $headers)->assertOk();

        $response = $this->postJson(
            "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/restart",
            [],
            $headers,
        )->assertCreated()
            ->assertJsonPath('closed_session.status', 'completed')
            ->assertJsonPath('session.status', 'active')
            ->assertJsonPath('session.format', 'open_play');

        $this->assertDatabaseHas('play_sessions', ['id' => $session['id'], 'status' => 'completed']);
        $this->assertNotSame($session['id'], $response->json('session.id'));
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('session.status', 'completed');
        $this->postJson(
            "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/restart",
            [],
            $headers,
        )->assertStatus(409);
    }

    public function test_tenant_members_cannot_read_or_change_another_tenants_sessions(): void
    {
        [$headers] = $this->registerOrganizer();
        $other = User::factory()->create();
        $otherTenant = Tenant::create(['name' => 'Private Club', 'slug' => 'private-club']);
        $otherTenant->users()->attach($other, ['role' => 'owner']);
        $otherSession = $otherTenant->playSessions()->create([
            'name' => 'Private Session',
            'public_token' => 'e04d32d1-80a1-4f0e-8f4d-6d3d3053c847',
        ]);

        $this->getJson("/api/v1/tenants/{$otherTenant->id}/sessions/{$otherSession->id}", $headers)->assertNotFound();
        $this->getJson("/api/v1/tenants/{$otherTenant->id}/sessions", $headers)->assertNotFound();
    }

    public function test_round_advancement_creates_winner_and_loser_bracket_matches(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Bracket Test'], $headers)->json();
        for ($index = 1; $index <= 8; $index++) {
            $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/players", ['name' => "Player {$index}"], $headers)
                ->assertCreated();
        }

        $matches = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/generate", [], $headers)
            ->assertCreated()->json('matches');
        foreach ($matches as $match) {
            $matchUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }

        $advanced = $this->postJson(
            "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/advance",
            [],
            $headers,
        )->assertCreated()->assertJsonPath('bracket', 'round')->json('matches');

        $this->assertCount(2, $advanced);
        $this->assertEqualsCanonicalizing(['winner', 'loser'], array_column($advanced, 'bracket'));
    }

    public function test_open_play_uses_random_opening_draw_and_crowns_a_bracket_champion(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Open Play'], $headers)
            ->assertCreated()
            ->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        $this->patchJson($sessionUrl, ['format' => 'open_play'], $headers)
            ->assertOk()
            ->assertJsonPath('format', 'open_play');

        for ($index = 1; $index <= 8; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }

        $matches = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()
            ->assertJsonCount(2, 'matches')
            ->json('matches');
        $this->assertSame([1, 1], array_column($matches, 'round'));
        $this->assertCount(0, array_filter($matches, fn (array $match) => ($match['bracket'] ?? null) !== null));
        $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertConflict();
        $openingPartners = [];
        foreach ($matches as $openingMatch) {
            foreach (['team_a', 'team_b'] as $teamKey) {
                $team = $openingMatch[$teamKey];
                sort($team, SORT_NUMERIC);
                $openingPartners[] = implode(':', $team);
            }
        }
        $firstBracketRound = true;

        while (true) {
            foreach ($matches as $match) {
                $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
                $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
                $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
                $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
            }
            if (in_array($matches[0]['bracket'] ?? null, ['final', 'reset'], true)) {
                break;
            }
            $advanced = $this->postJson("{$sessionUrl}/matches/advance", [], $headers)->assertCreated();
            $matches = $advanced->json('matches');
            if ($advanced->json('bracket') === 'final') {
                $this->assertSame('final', $matches[0]['bracket']);
            } else {
                $this->assertNotEmpty($matches);
                $this->assertContains($matches[0]['bracket'], ['winner', 'loser']);
                if ($firstBracketRound) {
                    foreach ($matches as $match) {
                        foreach (['team_a', 'team_b'] as $teamKey) {
                            $team = $match[$teamKey];
                            sort($team, SORT_NUMERIC);
                            $this->assertNotContains(implode(':', $team), $openingPartners, 'Open play should rotate partners when a new pairing is possible.');
                        }
                    }
                    $firstBracketRound = false;
                }
            }
        }

        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('tournament_complete', true)
            ->assertJsonCount(2, 'champion');
        $this->assertDatabaseHas('play_sessions', ['id' => $session['id'], 'format' => 'open_play']);
    }

    public function test_grand_final_loser_requires_a_reset_final(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Final Test'], $headers)->json();
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/players", ['name' => "Player {$index}"], $headers)
                ->assertCreated();
        }

        $openingMatch = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/generate", [], $headers)
            ->assertCreated()->json('matches.0');
        $openingUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$openingMatch['id']}";
        $this->postJson("{$openingUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$openingUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$openingUrl}/end", [], $headers)->assertOk();

        $grandFinal = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/advance", [], $headers)
            ->assertCreated()->assertJsonPath('bracket', 'final')->json('matches.0');
        $finalUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$grandFinal['id']}";
        $this->postJson("{$finalUrl}/start", [], $headers)->assertOk();
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('ongoing_matches.0.bracket', 'final')
            ->assertJsonPath('ongoing_matches.0.match_number', 2);
        $this->postJson("{$finalUrl}/score", ['team' => 'team_b', 'change' => 1], $headers)->assertOk();
        $reset = $this->postJson("{$finalUrl}/end", [], $headers)->assertOk()
            ->assertJsonPath('reset_match.bracket', 'reset')
            ->json('reset_match');
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('tournament_complete', false)
            ->assertJsonPath('champion', null);

        $resetUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$reset['id']}";
        $this->postJson("{$resetUrl}/start", [], $headers)->assertOk();
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('ongoing_matches.0.bracket', 'reset')
            ->assertJsonPath('ongoing_matches.0.match_number', 3);
        $this->postJson("{$resetUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$resetUrl}/end", [], $headers)->assertOk()->assertJsonPath('match.winner', 'team_a');
        $display = $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('tournament_complete', true)
            ->assertJsonPath('last_result.winner', 'team_a');
        $this->assertSame($display->json('last_result.team_a'), $display->json('champion'));
    }

    public function test_winner_bracket_team_becomes_champion_without_a_reset_final(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Final Test'], $headers)->json();
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/players", ['name' => "Player {$index}"], $headers)
                ->assertCreated();
        }

        $openingMatch = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/generate", [], $headers)
            ->assertCreated()->json('matches.0');
        $openingUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$openingMatch['id']}";
        $this->postJson("{$openingUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$openingUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$openingUrl}/end", [], $headers)->assertOk();

        $grandFinal = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/advance", [], $headers)
            ->assertCreated()->assertJsonPath('bracket', 'final')->json('matches.0');
        $finalUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$grandFinal['id']}";
        $this->postJson("{$finalUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$finalUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$finalUrl}/end", [], $headers)->assertOk()->assertJsonPath('reset_match', null);

        $display = $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('tournament_complete', true)
            ->assertJsonPath('last_result.winner', 'team_a');
        $this->assertSame($display->json('last_result.team_a'), $display->json('champion'));

        $invalidReset = GameMatch::query()->create([
            'tenant_id' => $tenantId,
            'play_session_id' => $session['id'],
            'round' => $grandFinal['round'] + 1,
            'team_a' => $grandFinal['team_a'],
            'team_b' => $grandFinal['team_b'],
            'bracket' => 'reset',
        ]);
        $this->postJson(
            "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$invalidReset->id}/start",
            [],
            $headers,
        )->assertConflict();
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('tournament_complete', true)
            ->assertJsonPath('champion', $display->json('champion'));

        $nextSession = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Next Session',
        ], $headers)->assertCreated()->json();
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$nextSession['id']}/players", [
                'name' => "Next Player {$index}",
            ], $headers)->assertCreated();
        }
        $nextMatch = $this->postJson(
            "/api/v1/tenants/{$tenantId}/sessions/{$nextSession['id']}/matches/generate",
            [],
            $headers,
        )->assertCreated()->json('matches.0');
        $this->postJson(
            "/api/v1/tenants/{$tenantId}/sessions/{$nextSession['id']}/matches/{$nextMatch['id']}/start",
            [],
            $headers,
        )->assertOk();
        $this->getJson('/api/v1/public/sessions/'.$nextSession['public_token'])
            ->assertOk()
            ->assertJsonPath('ongoing_matches.0.match_number', 1);
    }

    private function registerOrganizer(): array
    {
        $user = User::factory()->create();
        $tenant = Tenant::create([
            'name' => 'Community Pickleball',
            'slug' => 'community-pickleball',
            'subscription_plan' => 'Free Trial',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(7),
        ]);
        $tenant->users()->attach($user, ['role' => 'owner']);

        return [
            ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken],
            $tenant->id,
        ];
    }
}
