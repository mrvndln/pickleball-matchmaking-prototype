<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GameMatch;
use App\Models\PlaySession;
use Illuminate\Http\JsonResponse;

class PublicDisplayController extends Controller
{
    public function show(string $publicToken): JsonResponse
    {
        $session = PlaySession::query()
            ->where('public_token', $publicToken)
            ->with(['tenant:id,name,slug', 'matches' => fn ($query) => $query->orderBy('round')->orderBy('id')])
            ->firstOrFail();
        $players = $session->players()->get(['id', 'name'])->keyBy('id');
        $matches = $session->matches->values()->map(function (GameMatch $match, int $index) use ($players) {
            return [
                'id' => $match->id,
                'match_number' => $index + 1,
                'round' => $match->round,
                'bracket' => $match->bracket,
                'team_a' => collect($match->team_a)->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')->values(),
                'team_b' => collect($match->team_b)->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')->values(),
                'status' => $match->status,
                'score_a' => $match->score_a,
                'score_b' => $match->score_b,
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
        $resetIsRequired = $grandFinal?->status === 'completed' && $grandFinal->winner === 'team_b';
        $decidingMatch = $resetIsRequired
            ? $resetFinal
            : ($grandFinal?->status === 'completed' && $grandFinal->winner === 'team_a' ? $grandFinal : null);
        $champion = null;

        if ($decidingMatch?->status === 'completed' && $decidingMatch->winner) {
            $winningTeam = $decidingMatch->winner === 'team_a' ? $decidingMatch->team_a : $decidingMatch->team_b;
            $champion = collect($winningTeam)
                ->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')
                ->values();
        }

        return response()->json([
            'session' => $session->only(['id', 'name', 'status', 'format', 'play_type']),
            'tenant' => $session->tenant->only(['name', 'slug']),
            'ongoing_matches' => $matches->where('status', 'ongoing')->values(),
            'queued_matches' => $matches->where('status', 'queued')->values(),
            'last_result' => $newMatchStarted ? null : $lastResult,
            'tournament_complete' => $champion !== null,
            'champion' => $champion,
        ]);
    }
}
