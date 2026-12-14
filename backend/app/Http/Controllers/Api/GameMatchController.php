<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GameMatch;
use App\Models\PlaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GameMatchController extends Controller
{
    public function index(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);

        return response()->json($playSession->matches()->orderBy('round')->orderBy('id')->get());
    }

    public function generate(Request $request, string $tenant, string $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active') {
                return response()->json(['message' => 'This session is closed.'], 409);
            }
            if ($playSession->matches()->exists()) {
                return response()->json(['message' => 'The opening round has already been generated. Continue through the winner and loser brackets.'], 409);
            }

            $round = 1;
            $players = $playSession->players();
            $playerIds = $players->pluck('id')->all();
            $playersPerSide = $playSession->play_type === 'singles' ? 1 : 2;
            $playersPerMatch = $playersPerSide * 2;
            if (count($playerIds) < $playersPerMatch) {
                return response()->json(['message' => "At least {$playersPerMatch} players are required for {$playSession->play_type} play."], 422);
            }

            $created = [];
            shuffle($playerIds);
            for ($index = 0; $index + $playersPerMatch - 1 < count($playerIds); $index += $playersPerMatch) {
                $created[] = $playSession->matches()->create([
                    'tenant_id' => $playSession->tenant_id,
                    'round' => $round,
                    'team_a' => array_slice($playerIds, $index, $playersPerSide),
                    'team_b' => array_slice($playerIds, $index + $playersPerSide, $playersPerSide),
                ]);
            }
            $waitingPlayerIds = array_slice($playerIds, intdiv(count($playerIds), $playersPerMatch) * $playersPerMatch);
            if ($playSession->play_type === 'singles' && $waitingPlayerIds !== []) {
                $playSession->update([
                    'bracket_state' => [
                        'waiting_winner_teams' => array_map(fn (int $playerId) => [$playerId], $waitingPlayerIds),
                        'waiting_loser_teams' => [],
                    ],
                ]);
            }

            return response()->json([
                'matches' => $created,
                'waiting_player_ids' => $waitingPlayerIds,
            ], 201);
        });
    }

    public function advance(Request $request, string $tenant, string $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active') {
                return response()->json(['message' => 'This session is closed.'], 409);
            }
            $latestRound = $playSession->matches()->max('round');
            if (! $latestRound) {
                return response()->json(['message' => 'Generate the opening round first.'], 409);
            }

            $matches = $playSession->matches()->where('round', $latestRound)->orderBy('id')->get();
            if ($matches->contains(fn (GameMatch $match) => in_array($match->bracket, ['final', 'reset'], true))) {
                return response()->json(['message' => 'The final has already been generated or completed.'], 409);
            }
            if ($matches->isEmpty() || $matches->contains(fn (GameMatch $match) => $match->status !== 'completed')) {
                return response()->json(['message' => 'Complete every match in this round before advancing.'], 409);
            }

            $state = $playSession->bracket_state ?? [];
            $winnerTeams = $state['waiting_winner_teams'] ?? [];
            $loserTeams = $state['waiting_loser_teams'] ?? [];

            foreach ($matches as $match) {
                $winner = $match->winner === 'team_a' ? $match->team_a : $match->team_b;
                $loser = $match->winner === 'team_a' ? $match->team_b : $match->team_a;
                if ($match->bracket === 'loser') {
                    $loserTeams[] = $winner;
                } else {
                    $winnerTeams[] = $winner;
                    $loserTeams[] = $loser;
                }
            }

            if ($playSession->format === 'open_play' && $playSession->play_type === 'doubles') {
                $partnerHistory = $this->partnerHistory($playSession);
                $winnerTeams = $this->randomPartners($winnerTeams, $partnerHistory);
                $loserTeams = $this->randomPartners($loserTeams, $partnerHistory);
            }

            if (count($winnerTeams) === 1 && count($loserTeams) === 1) {
                $final = $playSession->matches()->create([
                    'tenant_id' => $playSession->tenant_id,
                    'round' => $latestRound + 1,
                    'team_a' => $winnerTeams[0],
                    'team_b' => $loserTeams[0],
                    'bracket' => 'final',
                ]);
                $playSession->update(['bracket_state' => []]);

                return response()->json(['bracket' => 'final', 'matches' => [$final]], 201);
            }

            $winnerResult = $this->createPairings($playSession, $winnerTeams, $latestRound + 1, 'winner');
            $loserResult = $this->createPairings($playSession, $loserTeams, $latestRound + 1, 'loser');
            if (! $winnerResult['matches'] && ! $loserResult['matches']) {
                return response()->json(['message' => 'There are not enough teams to form the next round.'], 409);
            }

            $playSession->update([
                'bracket_state' => [
                    'waiting_winner_teams' => $winnerResult['waiting'],
                    'waiting_loser_teams' => $loserResult['waiting'],
                ],
            ]);

            return response()->json([
                'bracket' => 'round',
                'matches' => [...$winnerResult['matches'], ...$loserResult['matches']],
                'waiting_winner_teams' => $winnerResult['waiting'],
                'waiting_loser_teams' => $loserResult['waiting'],
            ], 201);
        });
    }

    public function start(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        $game = DB::transaction(function () use ($request, $session, $match) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active') {
                return response()->json(['message' => 'This session is closed.'], 409);
            }
            $game = $this->matchQuery($request, $session)->lockForUpdate()->findOrFail($match);
            if ($game->status !== 'queued') {
                return response()->json(['message' => 'Only queued matches can be started.'], 409);
            }
            if ($game->bracket === 'reset') {
                $grandFinal = $playSession->matches()
                    ->where('bracket', 'final')
                    ->first();
                if ($grandFinal?->status !== 'completed' || $grandFinal->winner !== 'team_b') {
                    return response()->json([
                        'message' => 'A grand final reset is only played when the loser-bracket team wins the grand final.',
                    ], 409);
                }
            }
            $game->update(['status' => 'ongoing', 'started_at' => now()]);

            return response()->json($game->fresh());
        });

        return $game;
    }

    public function changeScore(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        $data = $request->validate([
            'team' => ['required', 'in:team_a,team_b'],
            'change' => ['required', 'integer', 'in:-1,1'],
        ]);
        $tenantId = $request->attributes->get('tenant')->id;

        $game = DB::transaction(function () use ($request, $session, $match, $data, $tenantId) {
            if ($this->sessionQuery($request)->lockForUpdate()->whereKey($session)->value('status') !== 'active') {
                abort(409, 'This session is closed.');
            }
            $game = $this->matchQuery($request, $session)->lockForUpdate()->findOrFail($match);
            if ($game->status !== 'ongoing') {
                abort(409, 'Scores can only be changed during an ongoing match.');
            }
            $scoreField = $data['team'] === 'team_a' ? 'score_a' : 'score_b';
            $score = max(0, $game->{$scoreField} + $data['change']);
            if ($score === $game->{$scoreField}) {
                abort(422, 'A score cannot be lower than zero.');
            }
            $game->update([$scoreField => $score]);
            $game->scoreEvents()->create([
                'tenant_id' => $tenantId,
                'user_id' => $request->user()->id,
                'team' => $data['team'],
                'change' => $data['change'],
                'score_after' => $score,
                'created_at' => now(),
            ]);

            return $game->fresh();
        });

        return response()->json($game);
    }

    public function end(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        return DB::transaction(function () use ($request, $session, $match) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active') {
                return response()->json(['message' => 'This session is closed.'], 409);
            }
            $game = $this->matchQuery($request, $session)->lockForUpdate()->findOrFail($match);
            if ($game->status !== 'ongoing') {
                return response()->json(['message' => 'Only ongoing matches can be ended.'], 409);
            }
            if ($game->score_a === $game->score_b) {
                return response()->json(['message' => 'A match cannot end with a tied score.'], 422);
            }

            $completedAt = now();
            $winner = $game->score_a > $game->score_b ? 'team_a' : 'team_b';
            $game->update([
                'status' => 'completed',
                'winner' => $winner,
                'completed_at' => $completedAt,
                'duration_seconds' => $game->started_at
                    ? max(0, (int) $game->started_at->diffInSeconds($completedAt, false))
                    : null,
            ]);

            $reset = null;
            if ($game->bracket === 'final' && $winner === 'team_b') {
                $resetTeams = [$game->team_a, $game->team_b];
                if ($playSession->format === 'open_play' && $playSession->play_type === 'doubles') {
                    $resetTeams = $this->randomPartners($resetTeams, $this->partnerHistory($playSession));
                }
                $reset = $playSession->matches()->create([
                    'tenant_id' => $playSession->tenant_id,
                    'round' => $game->round + 1,
                    'team_a' => $resetTeams[0],
                    'team_b' => $resetTeams[1],
                    'bracket' => 'reset',
                ]);
            }

            return response()->json(['match' => $game->fresh(), 'reset_match' => $reset], 200);
        });
    }

    private function createPairings(PlaySession $session, array $teams, int $round, string $bracket): array
    {
        $matches = [];
        for ($index = 0; $index + 1 < count($teams); $index += 2) {
            $matches[] = $session->matches()->create([
                'tenant_id' => $session->tenant_id,
                'round' => $round,
                'team_a' => $teams[$index],
                'team_b' => $teams[$index + 1],
                'bracket' => $bracket,
            ]);
        }

        return ['matches' => $matches, 'waiting' => array_slice($teams, count($matches) * 2)];
    }

    private function randomPartners(array $teams, array $partnerHistory): array
    {
        $players = array_values(array_unique(array_merge([], ...$teams)));
        if (count($players) < 2 || count($players) % 2 !== 0) {
            return $teams;
        }

        $bestPairing = array_chunk($players, 2);
        $fewestRepeatPartners = PHP_INT_MAX;
        for ($attempt = 0; $attempt < 64; $attempt++) {
            shuffle($players);
            $pairing = array_chunk($players, 2);
            $repeatPartners = 0;
            foreach ($pairing as $team) {
                if (isset($partnerHistory[$this->partnerKey($team)])) {
                    $repeatPartners++;
                }
            }
            if ($repeatPartners < $fewestRepeatPartners) {
                $bestPairing = $pairing;
                $fewestRepeatPartners = $repeatPartners;
            }
            if ($repeatPartners === 0) {
                break;
            }
        }

        return $bestPairing;
    }

    private function partnerHistory(PlaySession $session): array
    {
        $history = [];
        foreach ($session->matches()->get(['team_a', 'team_b']) as $match) {
            foreach ([$match->team_a, $match->team_b] as $team) {
                if (count($team) === 2) {
                    $history[$this->partnerKey($team)] = true;
                }
            }
        }

        return $history;
    }

    private function partnerKey(array $team): string
    {
        sort($team, SORT_NUMERIC);

        return implode(':', $team);
    }

    private function sessionQuery(Request $request)
    {
        return PlaySession::query()->where('tenant_id', $request->attributes->get('tenant')->id);
    }

    private function matchQuery(Request $request, string $session)
    {
        return GameMatch::query()
            ->where('tenant_id', $request->attributes->get('tenant')->id)
            ->where('play_session_id', $session);
    }
}
