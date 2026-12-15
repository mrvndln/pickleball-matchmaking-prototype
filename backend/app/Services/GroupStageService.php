<?php

namespace App\Services;

use App\Models\PlaySession;
use Illuminate\Validation\ValidationException;

class GroupStageService
{
    public function __construct(
        private readonly RoundRobinScheduler $roundRobin,
        private readonly StandingsService $standings,
    ) {}

    /** @return array<int, \App\Models\GameMatch> */
    public function generateGroups(PlaySession $session): array
    {
        $entries = $this->entries($session);
        $settings = $session->tournament_settings ?? [];
        $groupCount = max(2, (int) ($settings['number_of_groups'] ?? 2));
        $qualifiers = max(1, (int) ($settings['qualifiers_per_group'] ?? 2));
        if (count($entries) < $groupCount * 2 || $groupCount * $qualifiers < 2) {
            throw ValidationException::withMessages(['groups' => 'Add enough competitors for the configured groups and at least two knockout qualifiers.']);
        }

        $groupNames = array_map(fn (int $index) => $this->groupName($index), range(0, $groupCount - 1));
        $groups = array_fill_keys($groupNames, []);
        $assignments = [];
        $manualAssignments = $settings['manual_group_assignments'] ?? [];
        if (($settings['group_assignment_mode'] ?? 'random') === 'manual') {
            $entryKeys = array_map(fn (array $entry) => $this->entryKey($entry), $entries);
            $suppliedKeys = array_map('strval', array_keys($manualAssignments));
            sort($entryKeys);
            sort($suppliedKeys);
            if ($entryKeys !== $suppliedKeys) {
                throw ValidationException::withMessages(['manual_group_assignments' => 'Assign every tournament competitor to exactly one group before generating fixtures.']);
            }
        } else {
            shuffle($entries);
        }
        foreach ($entries as $index => $entry) {
            $key = $this->entryKey($entry);
            $group = ($settings['group_assignment_mode'] ?? 'random') === 'manual'
                ? (string) ($manualAssignments[$key] ?? '')
                : $groupNames[$index % $groupCount];
            if (! in_array($group, $groupNames, true)) {
                throw ValidationException::withMessages(['manual_group_assignments' => 'Choose a valid configured group for each competitor.']);
            }
            $groups[$group][] = $entry;
            $assignments[$key] = $group;
        }
        foreach ($groups as $group => $groupEntries) {
            if (count($groupEntries) < 2) {
                throw ValidationException::withMessages(['manual_group_assignments' => "Group {$group} must contain at least two competitors."]);
            }
        }
        $session->update(['bracket_state' => [
            'stage' => 'groups',
            'group_assignments' => $assignments,
            'group_names' => $groupNames,
        ]]);

        $settings = $session->tournament_settings ?? [];
        $schedule = [];
        foreach ($groups as $group => $groupEntries) {
            $fixtures = $this->roundRobin->scheduleEntries(
                $groupEntries,
                $settings['group_round_robin_type'] ?? 'full',
                (int) ($settings['group_matches_per_competitor'] ?? 3),
            );
            foreach ($fixtures as $fixture) {
                $schedule[] = ['group' => $group, ...$fixture];
            }
        }

        $matches = [];
        foreach ($schedule as $fixture) {
            $matches[] = $session->matches()->create([
                'tenant_id' => $session->tenant_id,
                'round' => $fixture['round'],
                'team_a' => $fixture['a'],
                'team_b' => $fixture['b'],
                'bracket' => 'group',
            ]);
        }

        return $matches;
    }

    /** @return array<int, \App\Models\GameMatch>|null */
    public function createKnockoutIfGroupsComplete(PlaySession $session): ?array
    {
        $state = $session->bracket_state ?? [];
        if (($state['stage'] ?? null) !== 'groups') {
            return null;
        }
        $groupMatches = $session->matches()->where('bracket', 'group')->where('status', '!=', 'cancelled')->get();
        if ($groupMatches->isEmpty() || $groupMatches->contains(fn ($match) => $match->status !== 'completed')) {
            return null;
        }

        $standings = $this->standings->forSession($session);
        $qualifiersPerGroup = max(1, (int) ($session->tournament_settings['qualifiers_per_group'] ?? 2));
        $qualified = [];
        $qualifiedByGroup = [];
        foreach ($state['group_names'] ?? [] as $group) {
            $groupRows = array_values(array_filter($standings, fn (array $row) => ($row['group'] ?? null) === $group));
            foreach (array_slice($groupRows, 0, $qualifiersPerGroup) as $row) {
                $entry = ['group' => $group, 'rank' => $row['group_rank'], 'players' => $row['player_ids']];
                $qualified[] = $entry;
                $qualifiedByGroup[$group][] = $entry;
            }
        }
        if (count($qualified) < 2) {
            throw ValidationException::withMessages(['groups' => 'At least two group qualifiers are required to create the knockout stage.']);
        }
        $qualifiedCount = count($qualified);
        if (count($qualifiedByGroup) === 2) {
            $groupNames = array_keys($qualifiedByGroup);
            $firstGroup = $qualifiedByGroup[$groupNames[0]];
            $secondGroup = $qualifiedByGroup[$groupNames[1]];
            $qualified = [];
            for ($rank = 1; $rank <= min(count($firstGroup), count($secondGroup)); $rank++) {
                $opponentRank = min(count($firstGroup), count($secondGroup)) + 1 - $rank;
                $qualified[] = $rank % 2 === 1
                    ? ['group' => $groupNames[0], 'rank' => $rank, 'players' => $firstGroup[$rank - 1]['players'], 'opponent' => $secondGroup[$opponentRank - 1]['players']]
                    : ['group' => $groupNames[1], 'rank' => $rank, 'players' => $secondGroup[$rank - 1]['players'], 'opponent' => $firstGroup[$opponentRank - 1]['players']];
            }
            $qualified = array_map(fn (array $entry) => [
                'group' => $entry['group'], 'rank' => $entry['rank'], 'players' => $entry['players'],
                'opponent' => $entry['opponent'],
            ], $qualified);
        } else {
            usort($qualified, fn (array $a, array $b) => $a['rank'] <=> $b['rank'] ?: strcmp($a['group'], $b['group']));
        }

        $latestRound = (int) $groupMatches->max('round');
        $created = [];
        $waiting = [];
        $pairs = count($qualifiedByGroup) === 2
            ? array_map(fn (array $entry) => [$entry['players'], $entry['opponent']], $qualified)
            : array_map(fn (array $pair) => array_map(fn (array $entry) => $entry['players'], $pair), array_chunk($qualified, 2));
        foreach ($pairs as $pair) {
            if (count($pair) < 2) {
                $waiting[] = $pair[0];
                continue;
            }
            $created[] = $session->matches()->create([
                'tenant_id' => $session->tenant_id,
                'round' => $latestRound + 1,
                'team_a' => $pair[0],
                'team_b' => $pair[1],
                'bracket' => $qualifiedCount === 2 ? 'final' : 'winner',
            ]);
        }
        $session->update(['bracket_state' => [
            'stage' => 'knockout',
            'group_assignments' => $state['group_assignments'] ?? [],
            'group_names' => $state['group_names'] ?? [],
            'waiting_winner_teams' => $waiting,
            'waiting_loser_teams' => [],
        ]]);

        return $created;
    }

    private function entries(PlaySession $session): array
    {
        if ($session->play_type === 'doubles') {
            if (! $session->teams_locked_at) {
                throw ValidationException::withMessages(['teams' => 'Preview and lock doubles teams before generating the tournament.']);
            }
            return $session->teams()->with('players:id')->orderBy('team_number')->get()
                ->map(fn ($team) => $team->players->pluck('id')->map(fn ($id) => (int) $id)->all())->all();
        }
        return $session->players()->where('checked_in', true)->orderBy('id')->pluck('id')
            ->map(fn ($id) => [(int) $id])->all();
    }

    private function entryKey(array $playerIds): string
    {
        sort($playerIds, SORT_NUMERIC);
        return implode(':', $playerIds);
    }

    private function groupName(int $index): string
    {
        $name = '';
        do {
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);
        return $name;
    }
}
