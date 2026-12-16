<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use App\Services\StandingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(private readonly StandingsService $standings) {}

    public function show(Request $request, string $tenant, string $session): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:summary,registration,attendance,teams,matches,brackets,standings,player_statistics,team_statistics,court_utilization,champions'],
        ]);
        $playSession = PlaySession::query()
            ->where('tenant_id', $request->attributes->get('tenant')->id)
            ->with(['players', 'teams.players', 'matches.games', 'matches.court', 'courts'])
            ->findOrFail($session);
        $players = $playSession->players->keyBy('id');
        $matches = $playSession->matches->sortBy(['round', 'id'])->values();
        $playerNames = fn (array $ids) => collect($ids)->map(fn (int $id) => $players->get($id)?->name ?? 'Unknown player')->join(' + ');
        $scoreLabel = fn ($match) => $match->games->isNotEmpty()
            ? $match->games->map(fn ($game) => $game->score_a.'–'.$game->score_b)->join(', ')
            : $match->score_a.'–'.$match->score_b;
        $type = $data['type'];
        $completedReset = $matches->first(fn ($match) => $match->bracket === 'reset' && $match->status === 'completed');
        $grandFinal = $matches->first(fn ($match) => $match->bracket === 'final');
        $completedFinal = $completedReset ?? ($grandFinal?->status === 'completed'
            && ($playSession->tournament_format !== 'double_elimination' || $grandFinal->winner === 'team_a') ? $grandFinal : null);
        $championIds = $completedFinal?->winner === 'team_a' ? $completedFinal->team_a : ($completedFinal?->team_b ?? []);
        $runnerUpIds = $completedFinal?->winner === 'team_a' ? $completedFinal->team_b : ($completedFinal?->team_a ?? []);
        $hasPlayoffFinal = $matches->contains(fn ($match) => $match->bracket === 'final');
        $standingsWinnerIsChampion = in_array($playSession->tournament_format, ['round_robin', 'swiss'], true)
            && ! $hasPlayoffFinal
            && $matches->isNotEmpty()
            && $matches->every(fn ($match) => $match->status === 'completed');
        $openPlayWinnerIsChampion = $playSession->format === 'open_play'
            && $playSession->status === 'completed'
            && ! $matches->contains(fn ($match) => $match->bracket === 'final')
            && $matches->where('status', 'completed')->isNotEmpty();
        if ($type === 'champions' && ($standingsWinnerIsChampion || $openPlayWinnerIsChampion)) {
            $finalStandings = $this->standings->forSession($playSession);
            $championIds = $finalStandings[0]['player_ids'] ?? [];
            $runnerUpIds = $finalStandings[1]['player_ids'] ?? [];
        }

        $rows = match ($type) {
            'registration' => $playSession->players->map(fn ($player) => [
                'player' => $player->name,
                'checked_in' => $player->checked_in ? 'Yes' : 'No',
                'registered_at' => $player->created_at?->toDateTimeString(),
            ])->all(),
            'attendance' => $playSession->players->map(fn ($player) => [
                'player' => $player->name,
                'attendance' => $player->checked_in ? 'Present' : 'Absent',
                'matches_played' => $matches->where('status', 'completed')->filter(fn ($match) => in_array($player->id, [...$match->team_a, ...$match->team_b], true))->count(),
            ])->all(),
            'teams' => $playSession->teams->map(fn ($team) => [
                'team' => $team->name,
                'team_number' => $team->team_number,
                'players' => $team->players->pluck('name')->join(' + '),
            ])->all(),
            'matches' => $matches->map(fn ($match, int $index) => [
                'match' => $index + 1,
                'round' => $match->round,
                'bracket' => $match->bracket ?? 'Round Robin / Open Play',
                'team_a' => $playerNames($match->team_a),
                'team_b' => $playerNames($match->team_b),
                'court' => $match->court?->name ?? '',
                'scheduled_at' => $match->scheduled_at?->toDateTimeString(),
                'score' => $match->status === 'completed' ? $scoreLabel($match) : '',
                'winner' => $match->winner === 'team_a' ? $playerNames($match->team_a) : ($match->winner === 'team_b' ? $playerNames($match->team_b) : ''),
                'status' => ucfirst($match->status),
                'finished_at' => $match->completed_at?->toDateTimeString(),
            ])->all(),
            'brackets' => $matches->filter(fn ($match) => $match->bracket !== null)->map(fn ($match) => [
                'round' => $match->round,
                'bracket' => str_replace('_', ' ', $match->bracket),
                'team_a' => $playerNames($match->team_a),
                'team_b' => $playerNames($match->team_b),
                'score' => $match->status === 'completed' ? $scoreLabel($match) : '',
                'winner' => $match->winner === 'team_a' ? $playerNames($match->team_a) : ($match->winner === 'team_b' ? $playerNames($match->team_b) : ''),
                'status' => ucfirst($match->status),
            ])->values()->all(),
            'standings' => array_map(fn (array $row) => [
                'rank' => $row['rank'],
                'group' => $row['group'] ?? '',
                'group_rank' => $row['group_rank'] ?? '',
                'competitor' => $row['name'],
                'players' => implode(' + ', $row['player_names']),
                'played' => $row['matches_played'],
                'wins' => $row['wins'],
                'losses' => $row['losses'],
                'byes' => $row['byes'],
                'tournament_points' => $row['tournament_points'],
                'points_for' => $row['points_for'],
                'points_against' => $row['points_against'],
                'point_differential' => $row['point_differential'],
                'buchholz' => $row['buchholz_score'],
            ], $this->standings->forSession($playSession)),
            'player_statistics' => $playSession->players->map(function ($player) use ($matches) {
                $played = $matches->where('status', 'completed')->filter(fn ($match) => in_array($player->id, [...$match->team_a, ...$match->team_b], true));
                $wins = $played->filter(fn ($match) => ($match->winner === 'team_a' && in_array($player->id, $match->team_a, true)) || ($match->winner === 'team_b' && in_array($player->id, $match->team_b, true)))->count();
                return ['player' => $player->name, 'checked_in' => $player->checked_in ? 'Yes' : 'No', 'matches' => $played->count(), 'wins' => $wins, 'losses' => $played->count() - $wins];
            })->all(),
            'team_statistics' => $playSession->teams->map(function ($team) use ($matches) {
                $ids = $team->players->pluck('id')->map(fn ($id) => (int) $id)->all();
                $played = $matches->where('status', 'completed')->filter(fn ($match) => $match->team_a === $ids || $match->team_b === $ids
                    || (count($ids) === 2 && (array_diff($ids, $match->team_a) === [] || array_diff($ids, $match->team_b) === [])));
                $wins = $played->filter(fn ($match) => ($match->winner === 'team_a' && array_diff($ids, $match->team_a) === []) || ($match->winner === 'team_b' && array_diff($ids, $match->team_b) === []))->count();
                return ['team' => $team->name, 'players' => $team->players->pluck('name')->join(' + '), 'matches' => $played->count(), 'wins' => $wins, 'losses' => $played->count() - $wins];
            })->all(),
            'court_utilization' => $playSession->courts->map(function ($court) use ($matches) {
                $courtMatches = $matches->where('court_id', $court->id);
                return [
                    'court' => $court->name,
                    'availability' => $court->is_available ? 'Available' : 'Unavailable',
                    'assigned_matches' => $courtMatches->count(),
                    'completed_matches' => $courtMatches->where('status', 'completed')->count(),
                    'ongoing_matches' => $courtMatches->where('status', 'ongoing')->count(),
                    'queued_matches' => $courtMatches->where('status', 'queued')->count(),
                    'scheduled_matches' => $courtMatches->whereNotNull('scheduled_at')->count(),
                    'recorded_play_minutes' => round($courtMatches->where('status', 'completed')->sum('duration_seconds') / 60, 1),
                ];
            })->all(),
            'champions' => [[
                'champion' => $playerNames($championIds),
                'runner_up' => $playerNames($runnerUpIds),
                'championship_match' => $completedFinal?->id,
                'format' => $playSession->format === 'open_play' ? 'open play' : str_replace('_', ' ', $playSession->tournament_format),
            ]],
            default => [[
                'session' => $playSession->name,
                'session_type' => ucfirst(str_replace('_', ' ', $playSession->format)),
                'game_type' => ucfirst($playSession->play_type),
                'tournament_format' => str_replace('_', ' ', $playSession->tournament_format),
                'registered_players' => $playSession->players->count(),
                'checked_in_players' => $playSession->players->where('checked_in', true)->count(),
                'teams' => $playSession->teams->count(),
                'matches' => $matches->count(),
                'completed_matches' => $matches->where('status', 'completed')->count(),
                'ongoing_matches' => $matches->where('status', 'ongoing')->count(),
                'pending_matches' => $matches->where('status', 'queued')->count(),
            ]],
        };

        return response()->json([
            'session' => $playSession->only(['id', 'name', 'format', 'play_type', 'tournament_format', 'status']),
            'type' => $type,
            'generated_at' => now()->toIso8601String(),
            'rows' => $rows,
        ]);
    }
}
