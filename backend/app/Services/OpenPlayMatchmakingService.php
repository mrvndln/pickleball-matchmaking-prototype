<?php

namespace App\Services;

use App\Models\PlaySession;

class OpenPlayMatchmakingService
{
    /** @return array<int, \App\Models\GameMatch> */
    public function generateRound(PlaySession $session, int $round): array
    {
        $players = $session->players()->where('checked_in', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $playersPerMatch = $session->play_type === 'singles' ? 2 : 4;
        if (count($players) < $playersPerMatch) {
            return [];
        }

        $history = $session->matches()->get(['team_a', 'team_b']);
        $gamesPlayed = array_fill_keys($players, 0);
        $partnerHistory = [];
        $opponentHistory = [];
        foreach ($history as $match) {
            foreach ([$match->team_a, $match->team_b] as $team) {
                foreach ($team as $playerId) {
                    $gamesPlayed[(int) $playerId] = ($gamesPlayed[(int) $playerId] ?? 0) + 1;
                }
                if (count($team) === 2) {
                    $partnerHistory[$this->pairKey($team)] = true;
                }
            }
            foreach ($match->team_a as $playerA) {
                foreach ($match->team_b as $playerB) {
                    $opponentHistory[$this->pairKey([(int) $playerA, (int) $playerB])] = true;
                }
            }
        }

        shuffle($players);
        usort($players, fn (int $a, int $b) => ($gamesPlayed[$a] ?? 0) <=> ($gamesPlayed[$b] ?? 0));
        $players = array_slice($players, 0, intdiv(count($players), $playersPerMatch) * $playersPerMatch);
        $bestMatches = [];
        $fewestRepeats = PHP_INT_MAX;

        for ($attempt = 0; $attempt < 96; $attempt++) {
            $draw = $players;
            shuffle($draw);
            $roundMatches = array_chunk($draw, $playersPerMatch);
            $repeats = 0;
            foreach ($roundMatches as $group) {
                $repeats += $session->play_type === 'singles'
                    ? (int) isset($opponentHistory[$this->pairKey($group)])
                    : $this->pairingRepeatCost($group, $partnerHistory, $opponentHistory);
            }
            if ($repeats < $fewestRepeats) {
                $fewestRepeats = $repeats;
                $bestMatches = $roundMatches;
            }
            if ($repeats === 0) {
                break;
            }
        }

        $created = [];
        foreach ($bestMatches as $group) {
            $teams = $session->play_type === 'singles'
                ? [[$group[0]], [$group[1]]]
                : $this->leastRepeatingArrangement($group, $partnerHistory, $opponentHistory);
            $created[] = $session->matches()->create([
                'tenant_id' => $session->tenant_id,
                'round' => $round,
                'team_a' => $teams[0],
                'team_b' => $teams[1],
            ]);
        }

        return $created;
    }

    /** @param array<int, int> $group */
    private function pairingRepeatCost(array $group, array $partners, array $opponents): int
    {
        if (count($group) !== 4) {
            return PHP_INT_MAX;
        }
        $best = PHP_INT_MAX;
        foreach ([
            [[$group[0], $group[1]], [$group[2], $group[3]]],
            [[$group[0], $group[2]], [$group[1], $group[3]]],
            [[$group[0], $group[3]], [$group[1], $group[2]]],
        ] as $teams) {
            $cost = (int) isset($partners[$this->pairKey($teams[0])]) + (int) isset($partners[$this->pairKey($teams[1])]);
            foreach ($teams[0] as $playerA) {
                foreach ($teams[1] as $playerB) {
                    $cost += (int) isset($opponents[$this->pairKey([$playerA, $playerB])]);
                }
            }
            $best = min($best, $cost);
        }

        return $best;
    }

    /** @param array<int, int> $group */
    private function leastRepeatingArrangement(array $group, array $partners, array $opponents): array
    {
        $best = [[$group[0], $group[1]], [$group[2], $group[3]]];
        $fewestRepeats = PHP_INT_MAX;
        foreach ([
            [[$group[0], $group[1]], [$group[2], $group[3]]],
            [[$group[0], $group[2]], [$group[1], $group[3]]],
            [[$group[0], $group[3]], [$group[1], $group[2]]],
        ] as $teams) {
            $candidateRepeat = (int) isset($partners[$this->pairKey($teams[0])]) + (int) isset($partners[$this->pairKey($teams[1])]);
            foreach ($teams[0] as $playerA) {
                foreach ($teams[1] as $playerB) {
                    $candidateRepeat += (int) isset($opponents[$this->pairKey([$playerA, $playerB])]);
                }
            }
            if ($candidateRepeat < $fewestRepeats) {
                $best = $teams;
                $fewestRepeats = $candidateRepeat;
            }
        }

        return $best;
    }

    private function pairKey(array $players): string
    {
        sort($players, SORT_NUMERIC);

        return implode(':', $players);
    }
}
