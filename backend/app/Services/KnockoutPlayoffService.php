<?php

namespace App\Services;

use App\Models\PlaySession;
use Illuminate\Validation\ValidationException;

class KnockoutPlayoffService
{
    public function __construct(private readonly StandingsService $standings) {}

    /** @return array<int, \App\Models\GameMatch>|null */
    public function createIfReady(PlaySession $session): ?array
    {
        $settings = $session->tournament_settings ?? [];
        $qualifierCount = (int) ($settings['playoff_qualifiers'] ?? 0);
        if (! in_array($session->tournament_format, ['round_robin', 'swiss'], true) || $qualifierCount < 2) {
            return null;
        }
        if (($session->bracket_state['stage'] ?? null) === 'playoff'
            || $session->matches()->whereIn('bracket', ['winner', 'final'])->exists()) {
            return null;
        }

        $matches = $session->matches()->where('status', '!=', 'cancelled')->get();
        if ($matches->isEmpty() || $matches->contains(fn ($match) => $match->status !== 'completed')) {
            return null;
        }
        if ($session->tournament_format === 'swiss') {
            $lastRound = (int) $matches->max('round');
            if ($lastRound < max(1, (int) ($settings['number_of_rounds'] ?? 5))) {
                return null;
            }
        }

        $standings = $this->standings->forSession($session);
        $eligibleCount = min($qualifierCount, count($standings));
        if ($eligibleCount < 2) {
            throw ValidationException::withMessages(['playoff_qualifiers' => 'At least two eligible competitors are required for playoffs.']);
        }
        $qualified = array_map(fn (array $row) => $row['player_ids'], array_slice($standings, 0, $eligibleCount));
        $bracketSize = 1;
        while ($bracketSize < count($qualified)) $bracketSize *= 2;
        $byeCount = $bracketSize - count($qualified);
        $byes = array_slice($qualified, 0, $byeCount);
        $toPair = array_slice($qualified, $byeCount);
        $nextRound = (int) $matches->max('round') + 1;
        $created = [];
        $pairs = [];
        while (count($toPair) >= 2) $pairs[] = [array_shift($toPair), array_pop($toPair)];
        if (count($qualified) === 2) {
            $pairs = [[$qualified[0], $qualified[1]]];
            $byes = [];
        }
        foreach ($pairs as [$teamA, $teamB]) {
            $created[] = $session->matches()->create([
                'tenant_id' => $session->tenant_id,
                'round' => $nextRound,
                'team_a' => $teamA,
                'team_b' => $teamB,
                'bracket' => count($qualified) === 2 ? 'final' : 'winner',
            ]);
        }
        $session->update(['bracket_state' => [
            'stage' => 'playoff',
            'waiting_winner_teams' => $byes,
            'waiting_loser_teams' => [],
        ]]);

        return $created;
    }
}
