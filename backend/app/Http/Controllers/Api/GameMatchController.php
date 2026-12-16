<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GameMatch;
use App\Models\PlaySession;
use App\Services\OpenPlayMatchmakingService;
use App\Services\GroupStageService;
use App\Services\SessionAuditService;
use App\Services\RoundRobinScheduler;
use App\Services\SwissPairingService;
use App\Services\KnockoutPlayoffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GameMatchController extends Controller
{
    public function __construct(
        private readonly OpenPlayMatchmakingService $openPlayMatchmaking,
        private readonly RoundRobinScheduler $roundRobinScheduler,
        private readonly SwissPairingService $swissPairing,
        private readonly GroupStageService $groupStage,
        private readonly SessionAuditService $audit,
        private readonly KnockoutPlayoffService $playoffs,
    ) {}

    public function index(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);

        return response()->json($playSession->matches()->with('games')->orderBy('round')->orderBy('id')->get());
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
            $playerIds = $playSession->players()->where('checked_in', true)->pluck('id')->all();
            $playersPerSide = $playSession->play_type === 'singles' ? 1 : 2;
            $playersPerMatch = $playersPerSide * 2;
            $waitingEntries = [];
            if ($playSession->format === 'tournament' && $playSession->tournament_format === 'round_robin') {
                $created = $this->roundRobinScheduler->generate($playSession);
                $this->audit->record($playSession, $request->user()?->id, 'fixtures_generated', 'tournament', null, ['format' => 'round_robin', 'matches' => count($created)]);

                return response()->json(['matches' => $created, 'waiting_player_ids' => []], 201);
            }
            if ($playSession->format === 'tournament' && $playSession->tournament_format === 'group_knockout') {
                $created = $this->groupStage->generateGroups($playSession);
                $this->audit->record($playSession, $request->user()?->id, 'group_stage_generated', 'tournament', null, ['matches' => count($created)]);

                return response()->json(['matches' => $created, 'stage' => 'groups'], 201);
            }
            if ($playSession->format === 'tournament' && $playSession->tournament_format === 'swiss') {
                $result = $this->swissPairing->generateRound($playSession, 1);
                $this->audit->record($playSession, $request->user()?->id, 'swiss_round_generated', 'tournament', null, ['round' => 1, 'matches' => count($result['matches']), 'bye' => $result['bye']]);

                return response()->json([
                    'matches' => $result['matches'],
                    'bye_player_ids' => $result['bye'] ?? [],
                    'waiting_player_ids' => [],
                ], 201);
            }
            if ($playSession->format === 'tournament' && $playSession->play_type === 'doubles') {
                if (! $playSession->teams_locked_at) {
                    return response()->json(['message' => 'Preview and lock doubles teams before generating the tournament.'], 409);
                }
                $entries = $playSession->teams()->with('players:id')->orderBy('team_number')->get()
                    ->map(fn ($team) => $team->players->pluck('id')->map(fn ($id) => (int) $id)->all())->all();
                if (count($entries) < 2) {
                    return response()->json(['message' => 'At least two locked doubles teams are required.'], 422);
                }
                shuffle($entries);
                $created = [];
                foreach (array_chunk($entries, 2) as $index => $pair) {
                    if (count($pair) !== 2) {
                        $waitingEntries = $pair;
                        continue;
                    }
                    $created[] = $playSession->matches()->create([
                        'tenant_id' => $playSession->tenant_id,
                        'round' => 1,
                        'team_a' => $pair[0],
                        'team_b' => $pair[1],
                        'bracket' => $playSession->tournament_format === 'single_elimination' && count($entries) === 2 ? 'final' : null,
                    ]);
                }
                $this->audit->record($playSession, $request->user()?->id, 'opening_round_generated', 'tournament', null, ['format' => $playSession->tournament_format, 'matches' => count($created)]);
                $waitingPlayerIds = array_merge([], ...$waitingEntries);
                if ($waitingEntries !== []) {
                    $playSession->update(['bracket_state' => [
                        'waiting_winner_teams' => $waitingEntries,
                        'waiting_loser_teams' => [],
                    ]]);
                }

                return response()->json([
                    'matches' => $created,
                    'waiting_player_ids' => $waitingPlayerIds,
                    'waiting_team_ids' => $waitingEntries,
                ], 201);
            }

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
                    'bracket' => $playSession->format === 'open_play'
                        ? 'winner'
                        : ($playSession->tournament_format === 'single_elimination' && count($playerIds) === 2 ? 'final' : 'winner'),
                ]);
            }
            $this->audit->record($playSession, $request->user()?->id, 'opening_round_generated', 'tournament', null, ['format' => $playSession->format === 'open_play' ? 'open_play' : $playSession->tournament_format, 'matches' => count($created)]);
            $waitingPlayerIds = array_slice($playerIds, intdiv(count($playerIds), $playersPerMatch) * $playersPerMatch);
            if ($playSession->format === 'tournament' && $playSession->play_type === 'singles' && $waitingPlayerIds !== []) {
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

    public function manual(Request $request, string $tenant, string $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active' || $playSession->format !== 'open_play') {
                return response()->json(['message' => 'Manual match assignment is available only in an active Open Play session.'], 409);
            }
            if ($playSession->matches()->where('status', '!=', 'queued')->exists()) {
                return response()->json(['message' => 'Manual match assignment is available before the opening bracket matches start.'], 409);
            }
            $playersPerSide = $playSession->play_type === 'singles' ? 1 : 2;
            $data = $request->validate([
                'team_a' => ['required', 'array', 'size:'.$playersPerSide],
                'team_a.*' => ['required', 'integer', 'distinct'],
                'team_b' => ['required', 'array', 'size:'.$playersPerSide],
                'team_b.*' => ['required', 'integer', 'distinct'],
            ]);
            $playerIds = [...$data['team_a'], ...$data['team_b']];
            if (count(array_unique($playerIds)) !== $playersPerSide * 2) {
                return response()->json(['message' => 'A player can only appear once in a match.'], 422);
            }
            $checkedInIds = $playSession->players()->where('checked_in', true)->whereIn('id', $playerIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($checkedInIds) !== count($playerIds)) {
                return response()->json(['message' => 'Choose checked-in players from this session.'], 422);
            }
            $busyIds = $playSession->matches()->whereIn('status', ['queued', 'ongoing'])->get(['team_a', 'team_b'])
                ->flatMap(fn (GameMatch $match) => [...$match->team_a, ...$match->team_b])->unique()->all();
            if (array_intersect($playerIds, $busyIds) !== []) {
                return response()->json(['message' => 'One or more selected players already have a queued or ongoing match.'], 409);
            }
            $round = max(1, (int) $playSession->matches()->max('round'));
            $match = $playSession->matches()->create([
                'tenant_id' => $playSession->tenant_id,
                'round' => $round,
                'team_a' => array_map('intval', $data['team_a']),
                'team_b' => array_map('intval', $data['team_b']),
                'bracket' => $playSession->format === 'open_play' ? 'winner' : null,
            ]);
            $this->audit->record($playSession, $request->user()?->id, 'manual_match_created', 'match', $match->id, ['team_a' => $match->team_a, 'team_b' => $match->team_b, 'round' => $round]);
            return response()->json(['match' => $match], 201);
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
            $state = $playSession->bracket_state ?? [];
            $playoffStage = ($state['stage'] ?? null) === 'playoff';
            if ($playSession->format === 'tournament' && $playSession->tournament_format !== 'double_elimination'
                && $playSession->tournament_format !== 'single_elimination'
                && $playSession->tournament_format !== 'group_knockout'
                && ! ($playoffStage && in_array($playSession->tournament_format, ['round_robin', 'swiss'], true))) {
                return response()->json(['message' => 'This tournament format does not use bracket advancement.'], 409);
            }
            if ($playSession->format === 'tournament' && $playSession->tournament_format === 'swiss' && ! $playoffStage) {
                return response()->json(['message' => 'Swiss rounds are generated automatically after all current matches are completed.'], 409);
            }
            if ($playSession->tournament_format === 'group_knockout' && ($playSession->bracket_state['stage'] ?? null) === 'groups') {
                return response()->json(['message' => 'Group fixtures complete automatically into the knockout stage.'], 409);
            }

            $matches = $playSession->matches()->where('round', $latestRound)->where('status', '!=', 'cancelled')->orderBy('id')->get();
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

            if ($playSession->format === 'tournament' && ($playSession->tournament_format === 'single_elimination'
                || ($playSession->tournament_format === 'group_knockout' && ($state['stage'] ?? null) === 'knockout')
                || ($playoffStage && in_array($playSession->tournament_format, ['round_robin', 'swiss'], true)))) {
                $singleEliminationTeams = $state['waiting_winner_teams'] ?? [];
                foreach ($matches as $match) {
                    $singleEliminationTeams[] = $match->winner === 'team_a' ? $match->team_a : $match->team_b;
                }
                if (count($singleEliminationTeams) === 2) {
                    $final = $playSession->matches()->create([
                        'tenant_id' => $playSession->tenant_id,
                        'round' => $latestRound + 1,
                        'team_a' => $singleEliminationTeams[0],
                        'team_b' => $singleEliminationTeams[1],
                        'bracket' => 'final',
                    ]);
                    $extraMatches = [];
                    if (($playSession->tournament_settings['third_place_match'] ?? false)
                        && $matches->count() === 2
                        && $matches->every(fn (GameMatch $match) => $match->bracket === 'winner')) {
                        $semifinalLosers = $matches->map(fn (GameMatch $match) => $match->winner === 'team_a' ? $match->team_b : $match->team_a)->values();
                        $extraMatches[] = $playSession->matches()->create([
                            'tenant_id' => $playSession->tenant_id, 'round' => $latestRound + 1,
                            'team_a' => $semifinalLosers[0], 'team_b' => $semifinalLosers[1], 'bracket' => 'third_place',
                        ]);
                    }
                    $playSession->update(['bracket_state' => []]);
                    $this->audit->record($playSession, $request->user()?->id, 'tournament_final_created', 'match', $final->id);

                    return response()->json(['bracket' => 'final', 'matches' => [$final, ...$extraMatches]], 201);
                }

                $result = $this->createPairings($playSession, $singleEliminationTeams, $latestRound + 1, 'winner');
                if (! $result['matches']) {
                    return response()->json(['message' => 'There are not enough teams to form the next elimination round.'], 409);
                }
                $playSession->update(['bracket_state' => [
                    'waiting_winner_teams' => $result['waiting'],
                    'waiting_loser_teams' => [],
                ]]);
                $this->audit->record($playSession, $request->user()?->id, 'bracket_round_created', 'matches', null, ['round' => $latestRound + 1, 'matches' => count($result['matches']), 'format' => $playSession->tournament_format]);

                return response()->json([
                    'bracket' => 'round',
                    'matches' => $result['matches'],
                    'waiting_winner_teams' => $result['waiting'],
                    'waiting_loser_teams' => [],
                ], 201);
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
                $this->audit->record($playSession, $request->user()?->id, 'grand_final_created', 'match', $final->id);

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
            $this->audit->record($playSession, $request->user()?->id, 'bracket_round_created', 'matches', null, ['round' => $latestRound + 1, 'winner_matches' => count($winnerResult['matches']), 'loser_matches' => count($loserResult['matches'])]);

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
            $this->audit->record($playSession, $request->user()?->id, 'match_started', 'match', $game->id);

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
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active') {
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
            $this->audit->record($playSession, $request->user()?->id, 'score_changed', 'match', $game->id, ['team' => $data['team'], 'change' => $data['change'], 'score_after' => $score]);

            return $game->fresh();
        });

        return response()->json($game);
    }

    public function forfeit(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        $data = $request->validate([
            'winner' => ['required', 'in:team_a,team_b'],
            'type' => ['required', 'in:forfeit,walkover'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $game = DB::transaction(function () use ($request, $session, $match, $data) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active') return response()->json(['message' => 'This session is closed.'], 409);
            $game = $this->matchQuery($request, $session)->lockForUpdate()->findOrFail($match);
            if (! in_array($game->status, ['queued', 'ongoing'], true)) {
                return response()->json(['message' => 'Only queued or ongoing matches can be forfeited or awarded as a walkover.'], 409);
            }
            $awardScore = max(11, (int) ($playSession->tournament_settings['points_per_game'] ?? 0));
            $game->update([
                'status' => 'ongoing',
                'started_at' => $game->started_at ?? now(),
                'score_a' => $data['winner'] === 'team_a' ? $awardScore : 0,
                'score_b' => $data['winner'] === 'team_b' ? $awardScore : 0,
                'completion_type' => $data['type'],
                'result_note' => $data['note'] ?? null,
            ]);
            return $game->fresh();
        });
        if ($game instanceof JsonResponse) return $game;
        return $this->end($request, $tenant, $session, $match);
    }

    public function cancel(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        return DB::transaction(function () use ($request, $tenant, $session, $match) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status !== 'active') {
                return response()->json(['message' => 'This session is closed.'], 409);
            }
            $game = $this->matchQuery($request, $session)->lockForUpdate()->findOrFail($match);
            if ($game->status !== 'queued') return response()->json(['message' => 'Only queued matches can be cancelled.'], 409);
            if ($playSession->format === 'tournament'
                && $playSession->matches()->where('round', '>', $game->round)->exists()) {
                return response()->json(['message' => 'This match already has later tournament rounds. Its result can no longer be safely replaced.'], 409);
            }
            $game->update(['status' => 'cancelled', 'result_note' => 'Cancelled by organizer']);
            $this->audit->record($playSession, $request->user()?->id, 'match_cancelled', 'match', $game->id);
            $replacement = null;
            if ($playSession->format === 'tournament'
                || ($playSession->format === 'open_play' && $game->bracket !== null)) {
                $replacement = $playSession->matches()->create([
                    'tenant_id' => $playSession->tenant_id,
                    'round' => $game->round,
                    'team_a' => $game->team_a,
                    'team_b' => $game->team_b,
                    'bracket' => $game->bracket,
                    'court_id' => $game->court_id,
                    'scheduled_at' => $game->scheduled_at,
                    'estimated_duration_minutes' => $game->estimated_duration_minutes,
                ]);
                $this->audit->record($playSession, $request->user()?->id, 'tournament_match_requeued', 'match', $replacement->id, ['cancelled_match_id' => $game->id]);
            }
            $nextMatches = $this->generateOpenPlayNextRoundIfReady($playSession, $request->user()?->id);
            return response()->json(['match' => $game->fresh(), 'replacement_match' => $replacement, 'next_matches' => $nextMatches]);
        });
    }

    public function correctResult(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        $data = $request->validate([
            'score_a' => ['required', 'integer', 'min:0', 'max:500'],
            'score_b' => ['required', 'integer', 'min:0', 'max:500', 'different:score_a'],
            'note' => ['required', 'string', 'max:255'],
        ]);
        return DB::transaction(function () use ($request, $session, $match, $data) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            $tenantModel = $request->attributes->get('tenant');
            $membership = $tenantModel->users()->whereKey($request->user()->id)->first();
            if (! in_array($membership?->pivot?->role, ['owner', 'admin'], true)) {
                return response()->json(['message' => 'Only workspace owners or admins can correct a finalized result.'], 403);
            }
            $game = $this->matchQuery($request, $session)->lockForUpdate()->findOrFail($match);
            if ($game->status !== 'completed') return response()->json(['message' => 'Only completed match results can be corrected.'], 409);
            $scoreTarget = (int) ($playSession->tournament_settings['points_per_game'] ?? 0);
            if ($scoreTarget > 0 && max($data['score_a'], $data['score_b']) < $scoreTarget) {
                return response()->json(['message' => "A corrected game must reach {$scoreTarget} points."], 422);
            }
            if (($playSession->tournament_settings['win_by_two'] ?? false)
                && abs($data['score_a'] - $data['score_b']) < 2) {
                return response()->json(['message' => 'A corrected game must be won by at least two points.'], 422);
            }
            $hasDependentMatches = $playSession->matches()->where('round', '>', $game->round)->exists();
            if ($hasDependentMatches && ($playSession->format === 'open_play'
                || in_array($playSession->tournament_format, ['single_elimination', 'double_elimination', 'swiss', 'group_knockout'], true))) {
                return response()->json(['message' => 'This result already affected later match generation and cannot be corrected safely.'], 409);
            }
            $gameRows = $game->games()->get();
            $previous = [
                'score_a' => $game->score_a, 'score_b' => $game->score_b, 'winner' => $game->winner,
                'games' => $gameRows->map(fn ($row) => $row->only(['game_number', 'score_a', 'score_b', 'winner']))->all(),
            ];
            $lastGame = $gameRows->last();
            if ($lastGame) {
                $lastGame->update([
                    'score_a' => $data['score_a'],
                    'score_b' => $data['score_b'],
                    'winner' => $data['score_a'] > $data['score_b'] ? 'team_a' : 'team_b',
                ]);
            } else {
                $game->games()->create([
                    'game_number' => 1,
                    'score_a' => $data['score_a'],
                    'score_b' => $data['score_b'],
                    'winner' => $data['score_a'] > $data['score_b'] ? 'team_a' : 'team_b',
                ]);
            }
            $bestOf = (int) ($playSession->tournament_settings['best_of'] ?? 1);
            $isAwarded = in_array($game->completion_type, ['forfeit', 'walkover'], true);
            $winsA = $game->games()->where('winner', 'team_a')->count();
            $winsB = $game->games()->where('winner', 'team_b')->count();
            $gamesToWin = intdiv(max(1, $bestOf), 2) + 1;
            $winner = $bestOf > 1 && ! $isAwarded
                ? ($winsA >= $gamesToWin ? 'team_a' : ($winsB >= $gamesToWin ? 'team_b' : null))
                : ($data['score_a'] > $data['score_b'] ? 'team_a' : 'team_b');
            $game->update([
                'score_a' => $data['score_a'],
                'score_b' => $data['score_b'],
                'winner' => $winner,
                'status' => $winner === null ? 'ongoing' : 'completed',
                'completed_at' => $winner === null ? null : $game->completed_at,
                'completion_type' => 'corrected',
                'result_note' => $data['note'],
            ]);
            foreach (['team_a' => 'score_a', 'team_b' => 'score_b'] as $side => $field) {
                $change = $game->{$field} - $previous[$field];
                if ($change !== 0) {
                    $game->scoreEvents()->create([
                        'tenant_id' => $game->tenant_id,
                        'user_id' => $request->user()->id,
                        'team' => $side,
                        'change' => $change,
                        'score_after' => $game->{$field},
                        'created_at' => now(),
                    ]);
                }
            }
            $this->audit->record($playSession, $request->user()->id, 'match_result_corrected', 'match', $game->id, [
                'previous' => $previous,
                'corrected' => ['score_a' => $game->score_a, 'score_b' => $game->score_b, 'winner' => $winner, 'games_won' => [$winsA, $winsB]],
                'note' => $data['note'],
            ]);
            return response()->json($game->fresh()->load('games'));
        });
    }

    public function end(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        return DB::transaction(function () use ($request, $tenant, $session, $match) {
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
            $scoreTarget = (int) ($playSession->tournament_settings['points_per_game'] ?? 0);
            $winningScore = max($game->score_a, $game->score_b);
            $scoreMargin = abs($game->score_a - $game->score_b);
            if ($scoreTarget > 0 && $winningScore < $scoreTarget) {
                return response()->json(['message' => "A game must reach {$scoreTarget} points before it can end."], 422);
            }
            if (($playSession->tournament_settings['win_by_two'] ?? false) && $scoreMargin < 2) {
                return response()->json(['message' => 'A game must be won by at least two points.'], 422);
            }

            $completedAt = now();
            $gameWinner = $game->score_a > $game->score_b ? 'team_a' : 'team_b';
            $bestOf = in_array((int) ($playSession->tournament_settings['best_of'] ?? 1), [1, 3, 5], true)
                ? (int) ($playSession->tournament_settings['best_of'] ?? 1) : 1;
            $isAwarded = in_array($game->completion_type, ['forfeit', 'walkover'], true);
            if (! $isAwarded) {
                $game->games()->create([
                    'game_number' => $game->games()->count() + 1,
                    'score_a' => $game->score_a,
                    'score_b' => $game->score_b,
                    'winner' => $gameWinner,
                ]);
                $gamesToWin = intdiv($bestOf, 2) + 1;
                $winsA = $game->games()->where('winner', 'team_a')->count();
                $winsB = $game->games()->where('winner', 'team_b')->count();
                if (max($winsA, $winsB) < $gamesToWin) {
                    $game->update(['score_a' => 0, 'score_b' => 0]);
                    $this->audit->record($playSession, $request->user()?->id, 'match_game_completed', 'match', $game->id, [
                        'game_number' => $game->games()->count(), 'score_a' => $game->games()->latest('game_number')->value('score_a'),
                        'score_b' => $game->games()->latest('game_number')->value('score_b'), 'games_won' => [$winsA, $winsB],
                    ]);

                    return response()->json([
                        'match' => $game->fresh()->load('games'), 'game_completed' => true,
                        'match_completed' => false, 'games_won' => ['team_a' => $winsA, 'team_b' => $winsB],
                        'games_to_win' => $gamesToWin, 'reset_match' => null, 'next_matches' => [],
                    ]);
                }
            }
            $winner = $isAwarded ? $gameWinner : ($winsA > $winsB ? 'team_a' : 'team_b');
            $game->update([
                'status' => 'completed',
                'winner' => $winner,
                'completed_at' => $completedAt,
                'duration_seconds' => $game->started_at
                    ? max(0, (int) $game->started_at->diffInSeconds($completedAt, false))
                    : null,
            ]);
            $this->audit->record($playSession, $request->user()?->id, 'match_completed', 'match', $game->id, [
                'team_a' => $game->team_a, 'team_b' => $game->team_b,
                'score_a' => $game->score_a, 'score_b' => $game->score_b, 'winner' => $winner,
                'completion_type' => $game->completion_type ?? 'normal', 'result_note' => $game->result_note,
            ]);

            $reset = null;
            if ($game->bracket === 'final' && $winner === 'team_b'
                && in_array($playSession->format, ['tournament', 'open_play'], true)
                && $playSession->tournament_format === 'double_elimination') {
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

            $nextMatches = $this->generateOpenPlayNextRoundIfReady($playSession, $request->user()?->id);

            if ($playSession->format === 'tournament' && $playSession->tournament_format === 'swiss') {
                $latestRound = (int) $playSession->matches()->max('round');
                $roundMatches = $playSession->matches()->where('round', $latestRound)->where('status', '!=', 'cancelled')->get();
                $roundLimit = max(1, (int) ($playSession->tournament_settings['number_of_rounds'] ?? 5));
                if ($latestRound < $roundLimit && $roundMatches->isNotEmpty()
                    && $roundMatches->every(fn (GameMatch $match) => $match->status === 'completed')) {
                    $result = $this->swissPairing->generateRound($playSession, $latestRound + 1);
                    $nextMatches = $result['matches'];
                    $this->audit->record($playSession, $request->user()?->id, 'swiss_round_generated', 'tournament', null, ['round' => $latestRound + 1, 'matches' => count($nextMatches), 'bye' => $result['bye']]);
                }
            }

            if ($playSession->format === 'tournament' && $playSession->tournament_format === 'group_knockout') {
                $createdKnockout = $this->groupStage->createKnockoutIfGroupsComplete($playSession);
                if ($createdKnockout !== null) {
                    $nextMatches = $createdKnockout;
                    $this->audit->record($playSession, $request->user()?->id, 'knockout_stage_generated', 'matches', null, ['matches' => count($createdKnockout)]);
                }
            }

            if ($playSession->format === 'tournament' && in_array($playSession->tournament_format, ['round_robin', 'swiss'], true)) {
                $createdPlayoff = $this->playoffs->createIfReady($playSession);
                if ($createdPlayoff !== null) {
                    $nextMatches = $createdPlayoff;
                    $this->audit->record($playSession, $request->user()?->id, 'knockout_playoff_generated', 'matches', null, ['format' => $playSession->tournament_format, 'matches' => count($createdPlayoff)]);
                }
            }

            $playSession->refresh();
            $format = $playSession->tournament_format;
            $stage = $playSession->bracket_state['stage'] ?? null;
            $usesBracketProgression = in_array($format, ['single_elimination', 'double_elimination'], true)
                || ($format === 'group_knockout' && $stage === 'knockout')
                || (in_array($format, ['round_robin', 'swiss'], true) && $stage === 'playoff');
            if (($playSession->format === 'tournament' && $usesBracketProgression)
                || ($playSession->format === 'open_play' && $playSession->tournament_format === 'double_elimination')) {
                $latestBracketRound = (int) $playSession->matches()->max('round');
                $completedRound = $playSession->matches()->where('round', $latestBracketRound)->where('status', '!=', 'cancelled')->get();
                if ($latestBracketRound > 0
                    && $completedRound->isNotEmpty()
                    && $completedRound->every(fn (GameMatch $roundMatch) => $roundMatch->status === 'completed')
                    && ! $completedRound->contains(fn (GameMatch $roundMatch) => in_array($roundMatch->bracket, ['final', 'reset'], true))) {
                    $advanced = $this->advance($request, $tenant, $session);
                    if ($advanced->getStatusCode() === 201) {
                        $advanceData = $advanced->getData(true);
                        $nextMatches = $advanceData['matches'] ?? [];
                    }
                }
            }

            return response()->json(['match' => $game->fresh()->load('games'), 'reset_match' => $reset, 'next_matches' => $nextMatches, 'game_completed' => true, 'match_completed' => true], 200);
        });
    }

    private function generateOpenPlayNextRoundIfReady(PlaySession $session, ?int $userId = null): array
    {
        if ($session->format !== 'open_play' || $session->matches()->whereNotNull('bracket')->exists()) return [];
        $latestRound = (int) $session->matches()->max('round');
        if ($latestRound < 1) return [];
        $roundMatches = $session->matches()->where('round', $latestRound)->get();
        if ($roundMatches->isEmpty() || $roundMatches->contains(fn (GameMatch $match) => ! in_array($match->status, ['completed', 'cancelled'], true))) return [];

        $winnerQueue = [];
        $loserQueue = [];
        foreach ($roundMatches->where('status', 'completed') as $roundMatch) {
            $winnerQueue[] = $roundMatch->winner === 'team_a' ? $roundMatch->team_a : $roundMatch->team_b;
            $loserQueue[] = $roundMatch->winner === 'team_a' ? $roundMatch->team_b : $roundMatch->team_a;
        }
        if ($session->play_type === 'doubles') {
            $partnerHistory = $this->partnerHistory($session);
            if ($winnerQueue !== []) $winnerQueue = $this->randomPartners($winnerQueue, $partnerHistory);
            if ($loserQueue !== []) $loserQueue = $this->randomPartners($loserQueue, $partnerHistory);
        }
        $matches = $this->openPlayMatchmaking->generateRound($session, $latestRound + 1);
        $session->update(['bracket_state' => [
            'waiting_winner_teams' => $winnerQueue,
            'waiting_loser_teams' => $loserQueue,
        ]]);
        $this->audit->record($session, $userId, 'open_play_round_generated', 'matches', null, ['round' => $latestRound + 1, 'matches' => count($matches)]);
        return $matches;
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
