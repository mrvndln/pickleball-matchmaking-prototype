<?php

namespace App\Services;

use App\Models\PlaySession;
use Illuminate\Validation\ValidationException;

class RoundRobinScheduler
{
    /** @return array<int, \App\Models\GameMatch> */
    public function generate(PlaySession $session): array
    {
        $entries = $this->entries($session);
        if (count($entries) < 2) {
            throw ValidationException::withMessages(['players' => 'At least two competitors are required for Round Robin.']);
        }

        $settings = $session->tournament_settings ?? [];
        $format = $settings['round_robin_type'] ?? 'full';
        $schedule = $this->scheduleEntries($entries, $format, (int) ($settings['matches_per_competitor'] ?? 3));

        $created = [];
        foreach ($schedule as $fixture) {
            $created[] = $session->matches()->create([
                'tenant_id' => $session->tenant_id,
                'round' => $fixture['round'],
                'team_a' => $fixture['a'],
                'team_b' => $fixture['b'],
            ]);
        }

        return $created;
    }

    /** @param array<int, array<int, int>> $entries
     *  @return array<int, array{round:int,a:array<int,int>,b:array<int,int>}> */
    public function scheduleEntries(array $entries, string $format = 'full', int $matchesPerCompetitor = 3): array
    {
        $schedule = $this->singleCycle($entries);
        if ($format === 'double') {
            $cycleLength = count($entries) % 2 === 0 ? count($entries) - 1 : count($entries);
            $schedule = [...$schedule, ...$this->singleCycle($entries, $cycleLength, true)];
        } elseif ($format === 'mini') {
            $schedule = $this->miniSchedule($entries, max(1, $matchesPerCompetitor));
        }

        return $schedule;
    }

    /** @return array<int, array<int, int>> */
    private function entries(PlaySession $session): array
    {
        if ($session->play_type === 'doubles') {
            if (! $session->teams_locked_at) {
                throw ValidationException::withMessages(['teams' => 'Preview and lock doubles teams before generating the tournament.']);
            }

            return $session->teams()->with('players:id')->orderBy('team_number')->get()
                ->map(fn ($team) => $team->players->pluck('id')->map(fn ($id) => (int) $id)->all())
                ->values()->all();
        }

        return $session->players()->where('checked_in', true)->orderBy('id')->pluck('id')
            ->map(fn ($id) => [(int) $id])->all();
    }

    /** @param array<int, array<int, int>> $entries
     *  @return array<int, array{round:int,a:array<int,int>,b:array<int,int>}> */
    private function singleCycle(array $entries, int $roundOffset = 0, bool $reverseSides = false): array
    {
        if (count($entries) % 2 === 1) {
            $entries[] = [];
        }
        $rotation = array_values($entries);
        $fixtures = [];
        $roundCount = count($rotation) - 1;
        $half = intdiv(count($rotation), 2);

        for ($round = 1; $round <= $roundCount; $round++) {
            for ($index = 0; $index < $half; $index++) {
                $a = $rotation[$index];
                $b = $rotation[count($rotation) - 1 - $index];
                if ($a === [] || $b === []) {
                    continue;
                }
                if ($reverseSides) {
                    [$a, $b] = [$b, $a];
                }
                $fixtures[] = ['round' => $roundOffset + $round, 'a' => $a, 'b' => $b];
            }
            $last = array_pop($rotation);
            array_splice($rotation, 1, 0, [$last]);
        }

        return $fixtures;
    }

    /** @param array<int, array<int, int>> $entries
     *  @return array<int, array{round:int,a:array<int,int>,b:array<int,int>}> */
    private function miniSchedule(array $entries, int $matchesPerCompetitor): array
    {
        $counts = array_fill_keys(array_keys($entries), 0);
        $selected = [];
        $roundOffset = 0;
        $competitorCount = count($entries);
        $maximumRounds = max(1, $matchesPerCompetitor * 3);

        while (min($counts) < $matchesPerCompetitor && $roundOffset < $maximumRounds) {
            $cycle = $this->singleCycle($entries, $roundOffset);
            $rounds = [];
            foreach ($cycle as $fixture) {
                $rounds[$fixture['round']][] = $fixture;
            }
            if ($rounds === []) {
                break;
            }
            foreach ($rounds as $fixtures) {
                foreach ($fixtures as $fixture) {
                    $indexA = array_search($fixture['a'], $entries, true);
                    $indexB = array_search($fixture['b'], $entries, true);
                    if ($indexA === false || $indexB === false || $counts[$indexA] >= $matchesPerCompetitor || $counts[$indexB] >= $matchesPerCompetitor) {
                        continue;
                    }
                    $selected[] = $fixture;
                    $counts[$indexA]++;
                    $counts[$indexB]++;
                }
            }
            $roundOffset += max(1, $competitorCount - ($competitorCount % 2 === 0 ? 1 : 0));
        }

        return $selected;
    }
}
