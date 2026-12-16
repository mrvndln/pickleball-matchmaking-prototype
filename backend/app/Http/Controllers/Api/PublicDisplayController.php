<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GameMatch;
use App\Models\PlaySession;
use App\Services\StandingsService;
use Illuminate\Http\JsonResponse;

class PublicDisplayController extends Controller
{
    public function __construct(private readonly StandingsService $standings) {}

    public function show(string $publicToken): JsonResponse
    {
        $session = PlaySession::query()
            ->where('public_token', $publicToken)
            ->with(['tenant:id,name,slug', 'matches' => fn ($query) => $query->with(['court', 'games'])->orderBy('round')->orderBy('id')])
            ->firstOrFail();
        $players = $session->players()->get(['id', 'name'])->keyBy('id');
        $matches = $session->matches->values()->map(function (GameMatch $match, int $index) use ($players) {
            return [
                'id' => $match->id,
                'match_number' => $index + 1,
                'round' => $match->round,
                'bracket' => $match->bracket,
                'court' => $match->court?->name,
                'scheduled_at' => $match->scheduled_at,
                'team_a' => collect($match->team_a)->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')->values(),
                'team_b' => collect($match->team_b)->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')->values(),
                'status' => $match->status,
                'score_a' => $match->score_a,
                'score_b' => $match->score_b,
                'games_won_a' => $match->games->where('winner', 'team_a')->count(),
                'games_won_b' => $match->games->where('winner', 'team_b')->count(),
                'game_scores' => $match->games->map(fn ($game) => $game->score_a.'–'.$game->score_b)->values(),
                'winner' => $match->winner,
                'started_at' => $match->started_at,
                'completed_at' => $match->completed_at,
            ];
        });

        $lastResult = $matches->where('status', 'completed')->sortByDesc('completed_at')->first();
        $newMatchStarted = $lastResult && $matches->contains(
            fn (array $match) => $match['status'] === 'ongoing'
                && $match['started_at']
                && $match['started_at']->greaterThan($lastResult['completed_at']),
        );
        $grandFinal = $session->matches->first(fn (GameMatch $match) => $match->bracket === 'final');
        $resetFinal = $session->matches->first(fn (GameMatch $match) => $match->bracket === 'reset');
        $resetIsRequired = $session->tournament_format === 'double_elimination'
            && $grandFinal?->status === 'completed'
            && $grandFinal->winner === 'team_b';
        $decidingMatch = $resetIsRequired
            ? $resetFinal
            : ($grandFinal?->status === 'completed'
                && (in_array($session->tournament_format, ['single_elimination', 'group_knockout', 'round_robin', 'swiss'], true) || $grandFinal->winner === 'team_a')
                ? $grandFinal
                : null);
        $champion = null;

        if ($decidingMatch?->status === 'completed' && $decidingMatch->winner) {
            $winningTeam = $decidingMatch->winner === 'team_a' ? $decidingMatch->team_a : $decidingMatch->team_b;
            $champion = collect($winningTeam)
                ->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')
                ->values();
        }
        $latestRound = (int) $session->matches->max('round');
        $latestRoundMatches = $session->matches->where('round', $latestRound)->where('status', '!=', 'cancelled');
        $roundLimit = max(1, (int) ($session->tournament_settings['number_of_rounds'] ?? 5));
        $swissComplete = $session->format === 'tournament'
            && $session->tournament_format === 'swiss'
            && $latestRound >= $roundLimit
            && $latestRoundMatches->isNotEmpty()
            && $latestRoundMatches->every(fn (GameMatch $match) => $match->status === 'completed')
            && (int) ($session->tournament_settings['playoff_qualifiers'] ?? 0) < 2;
        $roundRobinComplete = $session->format === 'tournament'
            && $session->tournament_format === 'round_robin'
            && $session->matches->isNotEmpty()
            && $session->matches->where('status', '!=', 'cancelled')->every(fn (GameMatch $match) => $match->status === 'completed')
            && ! $session->matches->contains(fn (GameMatch $match) => in_array($match->bracket, ['winner', 'final'], true));
        if ($champion === null && ($swissComplete || $roundRobinComplete)) {
            $leader = $this->standings->forSession($session)[0] ?? null;
            if ($leader) {
                $champion = collect($leader['player_ids'])
                    ->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')
                    ->values();
            }
        }
        if ($champion === null && $session->format === 'open_play' && $session->status === 'completed'
            && ! $session->matches->contains(fn (GameMatch $match) => $match->bracket === 'final')
            && $matches->where('status', 'completed')->isNotEmpty()) {
            $leader = $this->standings->forSession($session)[0] ?? null;
            if ($leader) {
                $champion = collect($leader['player_ids'])
                    ->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')
                    ->values();
            }
        }

        return response()->json([
            'session' => $session->only(['id', 'name', 'status', 'format', 'play_type', 'tournament_format']),
            'tenant' => $session->tenant->only(['name', 'slug']),
            'ongoing_matches' => $matches->where('status', 'ongoing')->values(),
            'queued_matches' => $matches->where('status', 'queued')->values(),
            'last_result' => $newMatchStarted ? null : $lastResult,
            'tournament_complete' => $champion !== null,
            'champion' => $champion,
        ]);
    }
}
