<?php

namespace Tests\Feature;

use App\Models\GameMatch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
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
        $this->lockRandomTeams($headers, $tenantId, $session['id']);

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
        $this->getJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/reports?type=summary", $headers)
            ->assertOk()->assertJsonPath('rows.0.registered_players', 4)->assertJsonPath('rows.0.completed_matches', 1);
        $this->getJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/reports?type=player_statistics", $headers)
            ->assertOk()->assertJsonCount(4, 'rows');
        $audit = $this->getJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/audit-log", $headers)->assertOk()->json();
        $this->assertContains('match_completed', array_column($audit, 'action'));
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

    public function test_doubles_teams_must_be_unique_and_locked_before_tournament_generation(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Manual Teams',
            'format' => 'tournament',
            'play_type' => 'doubles',
            'team_assignment_mode' => 'manual',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        $players = [];
        for ($index = 1; $index <= 4; $index++) {
            $players[] = $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)
                ->assertCreated()->json();
        }

        $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertConflict();
        $teamOne = $this->postJson("{$sessionUrl}/teams", [
            'name' => 'Aces',
            'player_ids' => [$players[0]['id'], $players[1]['id']],
        ], $headers)->assertCreated()->json();
        $this->postJson("{$sessionUrl}/teams", [
            'player_ids' => [$players[1]['id'], $players[2]['id']],
        ], $headers)->assertUnprocessable();
        $teamTwo = $this->postJson("{$sessionUrl}/teams", [
            'name' => 'Rallies',
            'player_ids' => [$players[2]['id'], $players[3]['id']],
        ], $headers)->assertCreated()->json();
        $teamOne = $this->patchJson("{$sessionUrl}/teams/{$teamOne['id']}", [
            'player_ids' => [$players[0]['id'], $players[2]['id']],
        ], $headers)->assertOk()->json();
        $this->patchJson("{$sessionUrl}/teams/{$teamOne['id']}", ['name' => 'Aces Updated'], $headers)
            ->assertOk()->assertJsonPath('name', 'Aces Updated');
        $teamTwo = $this->getJson("{$sessionUrl}/teams", $headers)->assertOk()->json('teams.1');
        $this->assertEqualsCanonicalizing([$players[1]['id'], $players[3]['id']], array_column($teamTwo['players'], 'id'));
        $this->postJson("{$sessionUrl}/teams/lock", [], $headers)
            ->assertOk()
            ->assertJsonCount(2, 'teams');

        $this->patchJson("{$sessionUrl}/players/{$players[0]['id']}", ['checked_in' => false], $headers)->assertConflict();
        $this->deleteJson("{$sessionUrl}/teams/{$teamOne['id']}", [], $headers)->assertUnprocessable();
        $this->assertDatabaseHas('play_sessions', [
            'id' => $session['id'],
            'team_assignment_mode' => 'manual',
        ]);

        $match = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->assertJsonCount(1, 'matches')->json('matches.0');
        $expectedTeams = [[$players[0]['id'], $players[2]['id']], [$players[1]['id'], $players[3]['id']]];
        $actualTeams = [$match['team_a'], $match['team_b']];
        foreach ($actualTeams as &$actualTeam) sort($actualTeam, SORT_NUMERIC);
        unset($actualTeam);
        foreach ($expectedTeams as &$expectedTeam) sort($expectedTeam, SORT_NUMERIC);
        unset($expectedTeam);
        $this->assertEqualsCanonicalizing($expectedTeams, $actualTeams);
        $this->assertNotSame($teamOne['id'], $teamTwo['id']);
    }

    public function test_random_team_preview_reports_an_odd_unpaired_player_and_refuses_to_lock(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Odd Check In',
            'format' => 'tournament',
            'play_type' => 'doubles',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 5; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }

        $this->postJson("{$sessionUrl}/teams/shuffle", [], $headers)
            ->assertOk()
            ->assertJsonCount(2, 'teams')
            ->assertJsonCount(1, 'unassigned_players');
        $this->postJson("{$sessionUrl}/teams/shuffle", [], $headers)->assertOk()->assertJsonCount(2, 'teams');
        $this->getJson($sessionUrl, $headers)->assertOk()->assertJsonCount(1, 'team_pairing_history');
        $this->postJson("{$sessionUrl}/teams/lock", [], $headers)->assertUnprocessable();
    }

    public function test_single_elimination_advances_only_winners_and_has_no_reset_final(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Single Elimination',
            'format' => 'tournament',
            'play_type' => 'doubles',
            'tournament_format' => 'single_elimination',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 6; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }
        $this->lockRandomTeams($headers, $tenantId, $session['id']);

        $opening = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->assertJsonCount(1, 'matches')->json('matches.0');
        $openingUrl = "{$sessionUrl}/matches/{$opening['id']}";
        $this->postJson("{$openingUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$openingUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $ended = $this->postJson("{$openingUrl}/end", [], $headers)->assertOk();

        $final = $ended->assertJsonPath('next_matches.0.bracket', 'final')->json('next_matches.0');
        $finalUrl = "{$sessionUrl}/matches/{$final['id']}";
        $this->postJson("{$finalUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$finalUrl}/score", ['team' => 'team_b', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$finalUrl}/end", [], $headers)->assertOk()->assertJsonPath('reset_match', null);

        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()->assertJsonPath('tournament_complete', true)
            ->assertJsonCount(2, 'champion');
    }

    public function test_round_robin_generates_unique_fixtures_and_calculates_standings(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Full Round Robin',
            'format' => 'tournament',
            'play_type' => 'singles',
            'tournament_format' => 'round_robin',
            'tournament_settings' => ['round_robin_type' => 'full'],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }

        $matches = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->assertJsonCount(6, 'matches')->json('matches');
        $opponents = [];
        foreach ($matches as $match) {
            $this->assertNull($match['bracket'] ?? null);
            $pair = [$match['team_a'][0], $match['team_b'][0]];
            sort($pair, SORT_NUMERIC);
            $opponents[] = implode(':', $pair);
            $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }
        $this->assertCount(6, array_unique($opponents));

        $standings = $this->getJson("{$sessionUrl}/standings", $headers)
            ->assertOk()->assertJsonCount(4)->json();
        foreach ($standings as $row) {
            $this->assertSame(3, $row['matches_played']);
            $this->assertSame(3, $row['wins'] + $row['losses']);
            $this->assertSame($row['points_for'] - $row['points_against'], $row['point_differential']);
        }
    }

    public function test_mini_round_robin_balances_configured_matches_when_possible(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Mini Round Robin',
            'format' => 'tournament',
            'play_type' => 'singles',
            'tournament_format' => 'round_robin',
            'tournament_settings' => ['round_robin_type' => 'mini', 'matches_per_competitor' => 2],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 5; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }

        $matches = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->json('matches');
        $this->assertNotEmpty($matches);
        $counts = [];
        foreach ($matches as $match) {
            foreach ([$match['team_a'][0], $match['team_b'][0]] as $playerId) {
                $counts[$playerId] = ($counts[$playerId] ?? 0) + 1;
            }
        }
        $this->assertCount(5, $counts);
        $this->assertSame([2, 2, 2, 2, 2], array_values($counts));
    }

    public function test_round_robin_playoffs_seed_qualifiers_and_create_optional_third_place_match(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Round Robin Playoffs', 'format' => 'tournament', 'play_type' => 'singles',
            'tournament_format' => 'round_robin',
            'tournament_settings' => ['round_robin_type' => 'full', 'playoff_qualifiers' => 4, 'third_place_match' => true],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 4; $index++) $this->postJson("{$sessionUrl}/players", ['name' => "Qualifier {$index}"], $headers)->assertCreated();
        $fixtures = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches');
        foreach ($fixtures as $match) {
            $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $result = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }
        $semifinals = $result->json('next_matches');
        $this->assertCount(2, $semifinals);
        $this->assertSame(['winner', 'winner'], array_column($semifinals, 'bracket'));
        foreach ($semifinals as $match) {
            $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $advanced = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }
        $finals = $advanced->assertJsonPath('next_matches.0.bracket', 'final')->json('next_matches');
        $this->assertSame(['final', 'third_place'], array_column($finals, 'bracket'));
        $this->getJson("{$sessionUrl}/reports?type=brackets", $headers)->assertOk()->assertJsonCount(4, 'rows');
    }

    public function test_cancelling_queued_tournament_match_requeues_the_same_competitors(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Requeued Final', 'format' => 'tournament', 'play_type' => 'singles',
            'tournament_format' => 'single_elimination',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        foreach (['A', 'B'] as $name) $this->postJson("{$sessionUrl}/players", ['name' => $name], $headers)->assertCreated();
        $match = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches.0');
        $result = $this->postJson("{$sessionUrl}/matches/{$match['id']}/cancel", [], $headers)->assertOk();
        $result->assertJsonPath('match.status', 'cancelled')
            ->assertJsonPath('replacement_match.bracket', 'final')
            ->assertJsonPath('replacement_match.team_a', $match['team_a'])
            ->assertJsonPath('replacement_match.team_b', $match['team_b']);
    }

    public function test_cancelled_tournament_match_does_not_block_automatic_round_progression(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Replacement Progression', 'format' => 'tournament', 'play_type' => 'singles',
            'tournament_format' => 'single_elimination',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 4; $index++) $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        $opening = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches');
        $this->assertCount(2, $opening);
        $cancelled = $this->postJson("{$sessionUrl}/matches/{$opening[0]['id']}/cancel", [], $headers)->assertOk()->json();
        $finalResult = null;
        foreach ([$opening[1], $cancelled['replacement_match']] as $match) {
            $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $finalResult = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }
        $finalResult->assertJsonPath('next_matches.0.bracket', 'final');
    }

    public function test_swiss_can_end_in_a_standings_seeded_knockout_final(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Swiss Playoff', 'format' => 'tournament', 'play_type' => 'singles',
            'tournament_format' => 'swiss',
            'tournament_settings' => ['number_of_rounds' => 1, 'initial_pairing' => 'seeded', 'playoff_qualifiers' => 2],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        foreach (['One', 'Two'] as $name) $this->postJson("{$sessionUrl}/players", ['name' => $name], $headers)->assertCreated();
        $match = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches.0');
        $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $result = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        $this->assertSame('final', $result->json('next_matches.0.bracket'));
        $this->getJson($sessionUrl, $headers)->assertOk()->assertJsonPath('bracket_state.stage', 'playoff');
    }

    public function test_swiss_generates_new_rounds_standings_and_non_repeating_byes(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Swiss Five',
            'format' => 'tournament',
            'play_type' => 'singles',
            'tournament_format' => 'swiss',
            'tournament_settings' => ['number_of_rounds' => 3, 'initial_pairing' => 'seeded'],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 5; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }

        $firstRound = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->assertJsonCount(2, 'matches')->assertJsonCount(1, 'bye_player_ids')->json();
        $byeIds = [$firstRound['bye_player_ids'][0]];
        $roundMatches = $firstRound['matches'];
        for ($round = 1; $round <= 3; $round++) {
            foreach ($roundMatches as $match) {
                $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
                $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
                $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
                $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
            }
            if ($round < 3) {
                $roundMatches = $ended->json('next_matches');
                $this->assertCount(2, $roundMatches);
                $this->assertSame($round + 1, $roundMatches[0]['round']);
                $currentEntryKeys = [];
                foreach ($roundMatches as $match) {
                    foreach ([$match['team_a'], $match['team_b']] as $side) {
                        $this->assertCount(1, $side);
                        $currentEntryKeys[] = $side[0];
                    }
                }
                $this->assertCount(4, array_unique($currentEntryKeys));
                $sessionState = $this->getJson($sessionUrl, $headers)->assertOk()->json('bracket_state');
                $currentBye = $sessionState['swiss_bye_history'];
                $byeOwner = array_key_first(array_filter($currentBye, fn ($history) => in_array($round + 1, $history, true)));
                $this->assertNotNull($byeOwner);
                $this->assertNotContains((int) explode(':', $byeOwner)[0], $byeIds, 'An odd-player bye should rotate when an eligible competitor has not received one.');
                $byeIds[] = (int) explode(':', $byeOwner)[0];
            }
        }
        $standings = $this->getJson("{$sessionUrl}/standings", $headers)->assertOk()->assertJsonCount(5)->json();
        foreach ($standings as $row) {
            $this->assertArrayHasKey('buchholz_score', $row);
            $this->assertSame($row['points_for'] - $row['points_against'], $row['point_differential']);
        }
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()->assertJsonPath('tournament_complete', true);
    }

    public function test_group_stage_generates_ranked_qualifiers_and_knockout_final(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Groups to Final',
            'format' => 'tournament',
            'play_type' => 'singles',
            'tournament_format' => 'group_knockout',
            'tournament_settings' => ['number_of_groups' => 2, 'qualifiers_per_group' => 2],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 8; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }

        $groupFixtures = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->assertJsonPath('stage', 'groups')->json('matches');
        $this->assertCount(12, $groupFixtures);
        foreach ($groupFixtures as $match) {
            $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }
        $knockout = $ended->json('next_matches');
        $this->assertCount(2, $knockout);
        $this->assertSame('winner', $knockout[0]['bracket']);
        $standings = $this->getJson("{$sessionUrl}/standings", $headers)->assertOk()->json();
        $this->assertCount(8, $standings);
        $this->assertCount(2, array_unique(array_column($standings, 'group')));
        foreach ($standings as $row) {
            $this->assertContains($row['group_rank'], [1, 2, 3, 4]);
        }

        foreach ($knockout as $match) {
            $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }
        $final = $ended->assertJsonPath('next_matches.0.bracket', 'final')->json('next_matches.0');
        $finalUrl = "{$sessionUrl}/matches/{$final['id']}";
        $this->postJson("{$finalUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$finalUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$finalUrl}/end", [], $headers)->assertOk();
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()->assertJsonPath('tournament_complete', true)->assertJsonCount(1, 'champion');
    }

    public function test_group_stage_respects_manual_group_assignments(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Manual Groups', 'format' => 'tournament', 'play_type' => 'singles',
            'tournament_format' => 'group_knockout', 'tournament_settings' => ['number_of_groups' => 2],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        $assignments = [];
        for ($index = 1; $index <= 8; $index++) {
            $player = $this->postJson("{$sessionUrl}/players", ['name' => "Group Player {$index}"], $headers)->assertCreated()->json();
            $assignments[(string) $player['id']] = $index <= 4 ? 'A' : 'B';
        }
        $this->patchJson($sessionUrl, ['tournament_settings' => [
            'group_assignment_mode' => 'manual', 'manual_group_assignments' => $assignments,
        ]], $headers)->assertOk();
        $fixtures = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches');
        $state = $this->getJson($sessionUrl, $headers)->assertOk()->json('bracket_state');
        $this->assertSame($assignments, $state['group_assignments']);
        foreach ($fixtures as $fixture) {
            $this->assertSame($state['group_assignments'][(string) $fixture['team_a'][0]], $state['group_assignments'][(string) $fixture['team_b'][0]]);
        }
    }

    public function test_court_scheduling_prevents_overlaps_and_assigns_unassigned_queue(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Court Scheduling',
            'format' => 'tournament',
            'play_type' => 'singles',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }
        $matches = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches');
        $courtOne = $this->postJson("{$sessionUrl}/courts", ['name' => 'Court 1'], $headers)->assertCreated()->json();
        $courtTwo = $this->postJson("{$sessionUrl}/courts", ['name' => 'Court 2'], $headers)->assertCreated()->json();
        $schedule = [
            'court_id' => $courtOne['id'],
            'scheduled_at' => '2026-12-16T10:00:00Z',
            'estimated_duration_minutes' => 60,
        ];
        $this->postJson("{$sessionUrl}/matches/{$matches[0]['id']}/schedule", $schedule, $headers)
            ->assertOk()->assertJsonPath('court.id', $courtOne['id']);
        $overlap = $this->postJson("{$sessionUrl}/matches/{$matches[1]['id']}/schedule", [
            ...$schedule,
            'scheduled_at' => '2026-12-16T10:30:00Z',
        ], $headers);
        $overlap->assertConflict();
        $this->postJson("{$sessionUrl}/matches/auto-assign-courts", [], $headers)
            ->assertOk()->assertJsonPath('count', 1);
        $this->postJson("{$sessionUrl}/matches/{$matches[1]['id']}/schedule", [
            'scheduled_at' => '2026-12-16T11:00:00Z',
        ], $headers)->assertOk();
        $this->patchJson("{$sessionUrl}/courts/{$courtTwo['id']}", ['is_available' => false], $headers)->assertOk();
        $this->postJson("{$sessionUrl}/matches/{$matches[0]['id']}/schedule", ['court_id' => $courtTwo['id']], $headers)->assertUnprocessable();
    }

    public function test_round_advancement_creates_winner_and_loser_bracket_matches(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Bracket Test'], $headers)->json();
        for ($index = 1; $index <= 8; $index++) {
            $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/players", ['name' => "Player {$index}"], $headers)
                ->assertCreated();
        }
        $this->lockRandomTeams($headers, $tenantId, $session['id']);

        $matches = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/generate", [], $headers)
            ->assertCreated()->json('matches');
        foreach ($matches as $match) {
            $matchUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        }

        $advanced = $ended->json('next_matches');

        $this->assertCount(2, $advanced);
        $this->assertEqualsCanonicalizing(['winner', 'loser'], array_column($advanced, 'bracket'));
    }

    public function test_open_play_advances_through_winner_and_loser_brackets(): void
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
        $this->assertSame(['winner', 'winner'], array_column($matches, 'bracket'));
        $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertConflict();
        $openingPartners = [];
        foreach ($matches as $openingMatch) {
            foreach (['team_a', 'team_b'] as $teamKey) {
                $team = $openingMatch[$teamKey];
                sort($team, SORT_NUMERIC);
                $openingPartners[] = implode(':', $team);
            }
        }
        $nextMatches = [];
        foreach ($matches as $match) {
            $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
            $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
            $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
            if ($ended->json('next_matches')) {
                $nextMatches = $ended->json('next_matches');
            }
        }

        $this->assertCount(2, $nextMatches);
        $this->assertSame([2, 2], array_column($nextMatches, 'round'));
        $this->assertEqualsCanonicalizing(['winner', 'loser'], array_column($nextMatches, 'bracket'));
        foreach ($nextMatches as $match) {
            foreach (['team_a', 'team_b'] as $teamKey) {
                $team = $match[$teamKey];
                sort($team, SORT_NUMERIC);
                $this->assertNotContains(implode(':', $team), $openingPartners, 'Open Play should avoid repeating partners when another pairing is possible.');
            }
        }
        $this->postJson("{$sessionUrl}/matches/advance", [], $headers)->assertConflict();
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('tournament_complete', false)
            ->assertJsonPath('champion', null);
        $this->assertDatabaseHas('play_sessions', ['id' => $session['id'], 'format' => 'open_play']);
    }

    public function test_open_play_bracket_final_crowns_champion_and_exposes_champion_report(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Open Play Championship',
            'format' => 'open_play',
            'play_type' => 'singles',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        $playersById = [];
        foreach (['Ada', 'Blake'] as $name) {
            $player = $this->postJson("{$sessionUrl}/players", ['name' => $name], $headers)->assertCreated()->json();
            $playersById[$player['id']] = $name;
        }

        $match = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->json('matches.0');
        $winnerName = $playersById[$match['team_a'][0]];
        $runnerUpName = $playersById[$match['team_b'][0]];
        $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
        foreach ([1, 1, 1] as $_) {
            $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        }
        $this->postJson("{$matchUrl}/score", ['team' => 'team_b', 'change' => 1], $headers)->assertOk();
        $openingResult = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        $final = $openingResult->json('next_matches.0');
        $this->assertSame('final', $final['bracket']);
        $finalUrl = "{$sessionUrl}/matches/{$final['id']}";
        $this->postJson("{$finalUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$finalUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$finalUrl}/end", [], $headers)->assertOk();

        $standings = $this->getJson("{$sessionUrl}/standings", $headers)->assertOk()->json();
        $this->assertSame($winnerName, $standings[0]['name']);
        $this->assertSame(2, $standings[0]['wins']);
        $this->assertSame(2, $standings[0]['matches_played']);

        $this->postJson("{$sessionUrl}/restart", [], $headers)->assertCreated();
        $this->getJson('/api/v1/public/sessions/'.$session['public_token'])
            ->assertOk()
            ->assertJsonPath('tournament_complete', true)
            ->assertJsonPath('champion', [$winnerName]);
        $this->getJson("{$sessionUrl}/reports?type=champions", $headers)
            ->assertOk()
            ->assertJsonPath('rows.0.champion', $winnerName)
            ->assertJsonPath('rows.0.runner_up', $runnerUpName)
            ->assertJsonPath('rows.0.format', 'open play');
    }

    public function test_open_play_doubles_tracks_players_through_rotating_bracket_partners(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Rotating Doubles',
            'format' => 'open_play',
            'play_type' => 'doubles',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }
        $match = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)
            ->assertCreated()->json('matches.0');
        $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $result = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        $this->assertSame('final', $result->json('next_matches.0.bracket'));

        $standings = $this->getJson("{$sessionUrl}/standings", $headers)
            ->assertOk()->assertJsonCount(4)->json();
        $this->assertSame(2, array_sum(array_column($standings, 'wins')));
        $this->assertSame(4, array_sum(array_column($standings, 'matches_played')));
    }

    public function test_open_play_allows_manual_opening_match_assignment_into_the_bracket(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Manual Open Play',
            'format' => 'open_play',
            'play_type' => 'singles',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        $players = [];
        for ($index = 1; $index <= 2; $index++) {
            $players[] = $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated()->json();
        }
        $manual = $this->postJson("{$sessionUrl}/matches/manual", [
            'team_a' => [$players[0]['id']],
            'team_b' => [$players[1]['id']],
        ], $headers)->assertCreated()->json('match');
        $this->postJson("{$sessionUrl}/matches/manual", [
            'team_a' => [$players[0]['id']],
            'team_b' => [$players[0]['id']],
        ], $headers)->assertUnprocessable();
        $matchUrl = "{$sessionUrl}/matches/{$manual['id']}";
        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        $this->assertCount(1, $ended->json('next_matches'));
        $this->assertSame(2, $ended->json('next_matches.0.round'));
        $this->assertSame('final', $ended->json('next_matches.0.bracket'));
    }

    public function test_forfeit_and_authorized_result_correction_are_audited_and_guard_progression(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Result Controls',
            'format' => 'tournament',
            'play_type' => 'singles',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }
        $matches = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches');
        $forfeit = $this->postJson("{$sessionUrl}/matches/{$matches[0]['id']}/forfeit", [
            'winner' => 'team_a', 'type' => 'forfeit', 'note' => 'Opponent withdrew',
        ], $headers)->assertOk()
            ->assertJsonPath('match.completion_type', 'forfeit')
            ->assertJsonPath('match.score_a', 11)->json('match');
        $corrected = $this->postJson("{$sessionUrl}/matches/{$forfeit['id']}/correct-result", [
            'score_a' => 5, 'score_b' => 11, 'note' => 'Score entered against wrong side',
        ], $headers)->assertOk()
            ->assertJsonPath('completion_type', 'corrected')
            ->assertJsonPath('winner', 'team_b');
        $this->assertSame('forfeit', $forfeit['completion_type']);

        $member = User::factory()->create();
        Tenant::findOrFail($tenantId)->users()->attach($member, ['role' => 'member']);
        $memberHeaders = ['Authorization' => 'Bearer '.$member->createToken('test')->plainTextToken];
        Auth::forgetGuards();
        $this->getJson('/api/v1/me', $memberHeaders)->assertOk()->assertJsonPath('user.id', $member->id);
        $this->getJson($sessionUrl, $memberHeaders)->assertOk()->assertJsonPath('can_correct_results', false);
        $this->postJson("{$sessionUrl}/matches/{$forfeit['id']}/correct-result", [
            'score_a' => 11, 'score_b' => 5, 'note' => 'Member cannot correct results',
        ], $memberHeaders)->assertForbidden();

        Auth::forgetGuards();
        $this->postJson("{$sessionUrl}/matches/{$matches[1]['id']}/forfeit", [
            'winner' => 'team_b', 'type' => 'walkover',
        ], $headers)->assertOk()->assertJsonPath('match.completion_type', 'walkover');
        $this->postJson("{$sessionUrl}/matches/{$forfeit['id']}/correct-result", [
            'score_a' => 11, 'score_b' => 5, 'note' => 'Too late to alter the bracket',
        ], $headers)->assertConflict();
        $actions = array_column($this->getJson("{$sessionUrl}/audit-log", $headers)->assertOk()->json(), 'action');
        $this->assertContains('match_result_corrected', $actions);
        $this->assertContains('match_completed', $actions);
    }

    public function test_configured_game_point_target_and_win_by_two_are_enforced(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Scoring Rules',
            'format' => 'open_play',
            'play_type' => 'singles',
            'tournament_settings' => ['points_per_game' => 11, 'win_by_two' => true],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 2; $index++) {
            $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        }
        $match = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches.0');
        $matchUrl = "{$sessionUrl}/matches/{$match['id']}";
        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
        for ($point = 0; $point < 10; $point++) $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        for ($point = 0; $point < 10; $point++) $this->postJson("{$matchUrl}/score", ['team' => 'team_b', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$matchUrl}/end", [], $headers)->assertUnprocessable();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$matchUrl}/end", [], $headers)->assertUnprocessable();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$matchUrl}/end", [], $headers)->assertOk()->assertJsonPath('match.score_a', 12);
    }

    public function test_best_of_three_tracks_each_game_and_only_advances_after_a_match_winner_exists(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Best of Three', 'format' => 'tournament', 'play_type' => 'singles', 'tournament_format' => 'round_robin',
            'tournament_settings' => ['best_of' => 3],
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        foreach (['A', 'B'] as $name) $this->postJson("{$sessionUrl}/players", ['name' => $name], $headers)->assertCreated();
        $match = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches.0');
        $matchUrl = "{$sessionUrl}/matches/{$match['id']}";

        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
        foreach (['team_a', 'team_b'] as $gameIndex => $scoringSide) {
            $this->postJson("{$matchUrl}/score", ['team' => $scoringSide, 'change' => 1], $headers)->assertOk();
            $result = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
            $result->assertJsonPath('match_completed', false)->assertJsonCount($gameIndex + 1, 'match.games');
        }

        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $this->postJson("{$matchUrl}/end", [], $headers)->assertOk()
            ->assertJsonPath('match_completed', true)
            ->assertJsonPath('match.winner', 'team_a')
            ->assertJsonCount(3, 'match.games');
        $this->postJson("{$matchUrl}/correct-result", ['score_a' => 0, 'score_b' => 1, 'note' => 'Correct the last game'], $headers)
            ->assertOk()->assertJsonPath('winner', 'team_b')->assertJsonPath('games.2.winner', 'team_b');
    }

    public function test_cancelling_a_queued_open_play_match_releases_players_and_advances_round(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", [
            'name' => 'Cancel Open Match', 'format' => 'open_play', 'play_type' => 'singles',
        ], $headers)->assertCreated()->json();
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}";
        for ($index = 1; $index <= 4; $index++) $this->postJson("{$sessionUrl}/players", ['name' => "Player {$index}"], $headers)->assertCreated();
        $matches = $this->postJson("{$sessionUrl}/matches/generate", [], $headers)->assertCreated()->json('matches');
        $cancelled = $this->postJson("{$sessionUrl}/matches/{$matches[0]['id']}/cancel", [], $headers)
            ->assertOk()->assertJsonPath('match.status', 'cancelled');
        $replacement = $cancelled->json('replacement_match');
        $this->assertSame('winner', $replacement['bracket']);
        $matchUrl = "{$sessionUrl}/matches/{$matches[1]['id']}";
        $this->postJson("{$matchUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$matchUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $ended = $this->postJson("{$matchUrl}/end", [], $headers)->assertOk();
        $this->assertSame([], $ended->json('next_matches'));
        $replacementUrl = "{$sessionUrl}/matches/{$replacement['id']}";
        $this->postJson("{$replacementUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$replacementUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $ended = $this->postJson("{$replacementUrl}/end", [], $headers)->assertOk();
        $this->assertCount(2, $ended->json('next_matches'));
        $this->assertSame([2, 2], array_column($ended->json('next_matches'), 'round'));
    }

    public function test_grand_final_loser_requires_a_reset_final(): void
    {
        [$headers, $tenantId] = $this->registerOrganizer();
        $session = $this->postJson("/api/v1/tenants/{$tenantId}/sessions", ['name' => 'Final Test'], $headers)->json();
        for ($index = 1; $index <= 4; $index++) {
            $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/players", ['name' => "Player {$index}"], $headers)
                ->assertCreated();
        }
        $this->lockRandomTeams($headers, $tenantId, $session['id']);

        $openingMatch = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/generate", [], $headers)
            ->assertCreated()->json('matches.0');
        $openingUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$openingMatch['id']}";
        $this->postJson("{$openingUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$openingUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $ended = $this->postJson("{$openingUrl}/end", [], $headers)->assertOk();

        $grandFinal = $ended->assertJsonPath('next_matches.0.bracket', 'final')->json('next_matches.0');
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
        $this->lockRandomTeams($headers, $tenantId, $session['id']);

        $openingMatch = $this->postJson("/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/generate", [], $headers)
            ->assertCreated()->json('matches.0');
        $openingUrl = "/api/v1/tenants/{$tenantId}/sessions/{$session['id']}/matches/{$openingMatch['id']}";
        $this->postJson("{$openingUrl}/start", [], $headers)->assertOk();
        $this->postJson("{$openingUrl}/score", ['team' => 'team_a', 'change' => 1], $headers)->assertOk();
        $ended = $this->postJson("{$openingUrl}/end", [], $headers)->assertOk();

        $grandFinal = $ended->assertJsonPath('next_matches.0.bracket', 'final')->json('next_matches.0');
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
        $this->lockRandomTeams($headers, $tenantId, $nextSession['id']);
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

    private function lockRandomTeams(array $headers, int $tenantId, int $sessionId): void
    {
        $sessionUrl = "/api/v1/tenants/{$tenantId}/sessions/{$sessionId}";
        $this->postJson("{$sessionUrl}/teams/shuffle", [], $headers)->assertOk();
        $this->postJson("{$sessionUrl}/teams/lock", [], $headers)->assertOk();
    }
}
