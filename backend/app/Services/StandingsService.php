<?php

namespace App\Services;

use App\Models\PlaySession;

class StandingsService
{
    /** @return array<int, array<string, mixed>> */
    public function forSession(PlaySession $session): array
    {
        if ($session->format === 'tournament' && ! in_array($session->tournament_format, ['round_robin', 'swiss', 'group_knockout'], true)) {
            return [];
        }
        $isSwiss = $session->tournament_format === 'swiss';
        $isGroupStage = $session->tournament_format === 'group_knockout';
        $byeHistory = $session->bracket_state['swiss_bye_history'] ?? [];
        $groupAssignments = $session->bracket_state['group_assignments'] ?? [];
        $openPlay = $session->format === 'open_play';

        $players = $session->players();
        if (! $openPlay) {
            $players->where('checked_in', true);
        }

        $entries = $session->play_type === 'doubles' && ! $openPlay
            ? $session->teams()->with('players:id,name')->orderBy('team_number')->get()->map(fn ($team) => [
                'key' => $this->entryKey($team->players->pluck('id')->all()),
                'competitor_id' => 'team-'.$team->id,
                'name' => $team->name,
                'player_names' => $team->players->pluck('name')->all(),
                'player_ids' => $team->players->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'group' => $groupAssignments[$this->entryKey($team->players->pluck('id')->all())] ?? null,
            ])->all()
            : $players->orderBy('id')->get()->map(fn ($player) => [
                'key' => $this->entryKey([$player->id]),
                'competitor_id' => 'player-'.$player->id,
                'name' => $player->name,
                'player_names' => [$player->name],
                'player_ids' => [(int) $player->id],
                'group' => $groupAssignments[$this->entryKey([$player->id])] ?? null,
            ])->all();

        $rows = [];
        foreach ($entries as $entry) {
            $rows[$entry['key']] = $entry + [
                'matches_played' => 0,
                'wins' => 0,
                'losses' => 0,
                'byes' => 0,
                'points_for' => 0,
                'points_against' => 0,
                'point_differential' => 0,
                'win_percentage' => 0.0,
            ];
        }
        $headToHead = [];
        $opponentKeys = [];

        $matches = $session->matches()->where('status', 'completed')->with('games');
        if ($isGroupStage) {
            $matches->where('bracket', 'group');
        }
        foreach ($matches->orderBy('round')->orderBy('id')->get() as $match) {
            $aKeys = $openPlay
                ? array_map(fn (int $id) => $this->entryKey([$id]), $match->team_a)
                : [$this->entryKey($match->team_a)];
            $bKeys = $openPlay
                ? array_map(fn (int $id) => $this->entryKey([$id]), $match->team_b)
                : [$this->entryKey($match->team_b)];
            $aKeys = array_values(array_filter($aKeys, fn (string $key) => isset($rows[$key])));
            $bKeys = array_values(array_filter($bKeys, fn (string $key) => isset($rows[$key])));
            if ($aKeys === [] || $bKeys === []) {
                continue;
            }
            $scoreA = $match->games->isNotEmpty() ? $match->games->sum('score_a') : $match->score_a;
            $scoreB = $match->games->isNotEmpty() ? $match->games->sum('score_b') : $match->score_b;
            foreach ($aKeys as $aKey) {
                $rows[$aKey]['matches_played']++;
                $rows[$aKey]['points_for'] += $scoreA;
                $rows[$aKey]['points_against'] += $scoreB;
                foreach ($bKeys as $bKey) $opponentKeys[$aKey][] = $bKey;
            }
            foreach ($bKeys as $bKey) {
                $rows[$bKey]['matches_played']++;
                $rows[$bKey]['points_for'] += $scoreB;
                $rows[$bKey]['points_against'] += $scoreA;
                foreach ($aKeys as $aKey) $opponentKeys[$bKey][] = $aKey;
            }

            $winningKeys = $match->winner === 'team_a' ? $aKeys : $bKeys;
            $losingKeys = $match->winner === 'team_a' ? $bKeys : $aKeys;
            foreach ($winningKeys as $winnerKey) {
                $rows[$winnerKey]['wins']++;
                foreach ($losingKeys as $loserKey) {
                    $headToHead[$winnerKey][$loserKey] = ($headToHead[$winnerKey][$loserKey] ?? 0) + 1;
                }
            }
            foreach ($losingKeys as $loserKey) {
                $rows[$loserKey]['losses']++;
            }
        }

        foreach ($rows as &$row) {
            $row['byes'] = count($byeHistory[$row['key']] ?? []);
            $row['tournament_points'] = $row['wins'] + ($isSwiss ? $row['byes'] : 0);
            $row['point_differential'] = $row['points_for'] - $row['points_against'];
            $row['win_percentage'] = $row['matches_played'] > 0
                ? round($row['wins'] / $row['matches_played'] * 100, 1)
                : 0.0;
            $row['head_to_head_wins'] = $headToHead[$row['key']] ?? [];
            $row['head_to_head_score'] = array_sum($row['head_to_head_wins']);
            $row['_entry_key'] = $row['key'];
            $row['buchholz_score'] = array_sum(array_map(
                fn (string $opponentKey) => ($rows[$opponentKey]['wins'] ?? 0) + ($isSwiss ? count($byeHistory[$opponentKey] ?? []) : 0),
                $opponentKeys[$row['key']] ?? [],
            ));
            $row['group_rank'] = 0;
            unset($row['key']);
        }
        unset($row);

        $rows = array_values($rows);
        $swissTiebreaker = $session->tournament_settings['swiss_tiebreaker'] ?? 'buchholz';
        usort($rows, static function (array $a, array $b) use ($isSwiss, $swissTiebreaker): int {
            $tieBreak = $isSwiss && $swissTiebreaker === 'buchholz'
                ? ($b['buchholz_score'] <=> $a['buchholz_score'])
                : 0;
            $headToHead = ($a['head_to_head_wins'][$b['_entry_key']] ?? 0) <=> ($b['head_to_head_wins'][$a['_entry_key']] ?? 0);
            return ($b['tournament_points'] <=> $a['tournament_points'])
                ?: $tieBreak
                ?: $headToHead
                ?: (($b['point_differential']) <=> ($a['point_differential']))
                ?: ($b['points_for'] <=> $a['points_for'])
                ?: strcasecmp($a['name'], $b['name']);
        });

        if ($isGroupStage) {
            $groupRanks = [];
            foreach ($rows as &$row) {
                $group = $row['group'] ?? '';
                $groupRanks[$group] = ($groupRanks[$group] ?? 0) + 1;
                $row['group_rank'] = $groupRanks[$group];
            }
            unset($row);
            usort($rows, static fn (array $a, array $b) => strcmp((string) ($a['group'] ?? ''), (string) ($b['group'] ?? '')) ?: ($a['group_rank'] <=> $b['group_rank']));
        }

        return array_map(function (array $row, int $index): array {
            $row['rank'] = $index + 1;
            unset($row['_entry_key']);
            return $row;
        }, $rows, array_keys($rows));
    }

    private function entryKey(array $playerIds): string
    {
        sort($playerIds, SORT_NUMERIC);

        return implode(':', $playerIds);
    }
}
