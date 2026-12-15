<?php

namespace App\Services;

use App\Models\PlaySession;

class SwissPairingService
{
    public function __construct(private readonly StandingsService $standings) {}

    /** @return array{matches: array<int, \App\Models\GameMatch>, bye: array<int,int>|null} */
    public function generateRound(PlaySession $session, int $round): array
    {
        $entries = $this->entries($session);
        if (count($entries) < 2) {
            throw \Illuminate\Validation\ValidationException::withMessages(['players' => 'At least two competitors are required for Swiss.']);
        }

        $standings = $this->standings->forSession($session);
        $statsByKey = [];
        foreach ($standings as $row) {
            $statsByKey[$this->entryKey($row['player_ids'])] = $row;
        }
        $entries = array_map(function (array $playerIds) use ($statsByKey) {
            $key = $this->entryKey($playerIds);
            return [
                'key' => $key,
                'player_ids' => $playerIds,
                'stats' => $statsByKey[$key] ?? ['rank' => count($statsByKey) + 1, 'wins' => 0, 'byes' => 0, 'tournament_points' => 0],
            ];
        }, $entries);

        if ($round === 1) {
            $pairing = ($session->tournament_settings['initial_pairing'] ?? 'random');
            if ($pairing === 'seeded') {
                usort($entries, fn (array $a, array $b) => min($a['player_ids']) <=> min($b['player_ids']));
            } else {
                shuffle($entries);
            }
        } else {
            usort($entries, fn (array $a, array $b) =>
                ($b['stats']['tournament_points'] ?? 0) <=> ($a['stats']['tournament_points'] ?? 0)
                ?: (($session->tournament_settings['swiss_tiebreaker'] ?? 'buchholz') === 'buchholz'
                    ? (($b['stats']['buchholz_score'] ?? 0) <=> ($a['stats']['buchholz_score'] ?? 0))
                    : (($b['stats']['point_differential'] ?? 0) <=> ($a['stats']['point_differential'] ?? 0)))
                ?: (($a['stats']['rank'] ?? 0) <=> ($b['stats']['rank'] ?? 0))
            );
        }

        $bye = null;
        if (count($entries) % 2 === 1) {
            $history = $session->bracket_state['swiss_bye_history'] ?? [];
            $candidates = array_values(array_filter($entries, fn (array $entry) => empty($history[$entry['key']])));
            if ($candidates === []) {
                $candidates = $entries;
            }
            $byeEntry = $round === 1 && ($session->tournament_settings['initial_pairing'] ?? 'random') === 'random'
                ? $candidates[array_rand($candidates)]
                : $candidates[array_key_last($candidates)];
            $bye = $byeEntry['player_ids'];
            $entries = array_values(array_filter($entries, fn (array $entry) => $entry['key'] !== $byeEntry['key']));
            $history[$byeEntry['key']] ??= [];
            $history[$byeEntry['key']][] = $round;
            $session->update(['bracket_state' => [...($session->bracket_state ?? []), 'swiss_bye_history' => $history]]);
        }

        $opponents = $this->opponentHistory($session);
        $matches = [];
        while (count($entries) >= 2) {
            $first = array_shift($entries);
            $bestIndex = null;
            $bestCost = PHP_INT_MAX;
            foreach ($entries as $index => $candidate) {
                $repeatCost = isset($opponents[$first['key']][$candidate['key']]) ? 1000 : 0;
                $scoreGap = abs(($first['stats']['tournament_points'] ?? 0) - ($candidate['stats']['tournament_points'] ?? 0));
                $cost = $repeatCost + $scoreGap;
                if ($cost < $bestCost) {
                    $bestCost = $cost;
                    $bestIndex = $index;
                }
            }
            $opponent = array_splice($entries, (int) $bestIndex, 1)[0];
            $matches[] = $session->matches()->create([
                'tenant_id' => $session->tenant_id,
                'round' => $round,
                'team_a' => $first['player_ids'],
                'team_b' => $opponent['player_ids'],
            ]);
        }

        return ['matches' => $matches, 'bye' => $bye];
    }

    private function entries(PlaySession $session): array
    {
        if ($session->play_type === 'doubles') {
            if (! $session->teams_locked_at) {
                throw \Illuminate\Validation\ValidationException::withMessages(['teams' => 'Preview and lock doubles teams before generating the tournament.']);
            }

            return $session->teams()->with('players:id')->orderBy('team_number')->get()
                ->map(fn ($team) => $team->players->pluck('id')->map(fn ($id) => (int) $id)->all())->all();
        }

        return $session->players()->where('checked_in', true)->orderBy('id')->pluck('id')
            ->map(fn ($id) => [(int) $id])->all();
    }

    private function opponentHistory(PlaySession $session): array
    {
        $history = [];
        foreach ($session->matches()->get(['team_a', 'team_b']) as $match) {
            $a = $this->entryKey($match->team_a);
            $b = $this->entryKey($match->team_b);
            $history[$a][$b] = true;
            $history[$b][$a] = true;
        }

        return $history;
    }

    private function entryKey(array $playerIds): string
    {
        sort($playerIds, SORT_NUMERIC);

        return implode(':', $playerIds);
    }
}
