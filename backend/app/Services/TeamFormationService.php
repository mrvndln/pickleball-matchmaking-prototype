<?php

namespace App\Services;

use App\Models\PlaySession;
use App\Models\SessionTeam;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamFormationService
{
    public function shuffle(PlaySession $session): void
    {
        DB::transaction(function () use ($session) {
            $session = PlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $this->assertEditable($session);
            $this->recordPairingHistory($session, 'shuffle');
            $playerIds = $session->players()->where('checked_in', true)->pluck('id')->all();
            shuffle($playerIds);
            $session->teams()->delete();
            $session->update(['team_assignment_mode' => 'random']);
            foreach (array_chunk($playerIds, 2) as $index => $pair) {
                if (count($pair) !== 2) {
                    continue;
                }
                $team = $session->teams()->create([
                    'tenant_id' => $session->tenant_id,
                    'team_number' => $index + 1,
                    'name' => 'Team '.($index + 1),
                ]);
                $team->players()->attach($pair);
            }
        });
    }

    public function create(PlaySession $session, string $name, array $playerIds): SessionTeam
    {
        return DB::transaction(function () use ($session, $name, $playerIds) {
            $session = PlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $this->assertEditable($session);
            $players = $this->checkedInPlayers($session, $playerIds);
            if ($players->count() !== 2) {
                throw ValidationException::withMessages(['player_ids' => 'A doubles team must have exactly two checked-in players.']);
            }
            $this->assertPlayersUnassigned($players->modelKeys());
            $this->recordPairingHistory($session, 'manual_pairing');
            $number = ((int) $session->teams()->max('team_number')) + 1;
            $team = $session->teams()->create([
                'tenant_id' => $session->tenant_id,
                'team_number' => $number,
                'name' => $name !== '' ? $name : 'Team '.$number,
            ]);
            $team->players()->attach($players->modelKeys());
            $session->update(['team_assignment_mode' => 'manual']);
            return $team->load('players');
        });
    }

    public function update(PlaySession $session, SessionTeam $team, string $name, array $playerIds): SessionTeam
    {
        return DB::transaction(function () use ($session, $team, $name, $playerIds) {
            $session = PlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $this->assertEditable($session);
            $team = $session->teams()->lockForUpdate()->findOrFail($team->id);
            $players = $this->checkedInPlayers($session, $playerIds);
            if ($players->count() !== 2) {
                throw ValidationException::withMessages(['player_ids' => 'A doubles team must have exactly two checked-in players.']);
            }
            $this->recordPairingHistory($session, 'edit_team');
            $requestedIds = $players->modelKeys();
            $currentIds = $team->players()->pluck('players.id')->map(fn ($id) => (int) $id)->all();
            $outsideAssignments = DB::table('session_team_players')
                ->whereIn('player_id', $requestedIds)
                ->where('session_team_id', '!=', $team->id)
                ->get(['player_id', 'session_team_id']);
            $otherTeamIds = $outsideAssignments->pluck('session_team_id')->unique()->values();
            if ($otherTeamIds->count() > 1) {
                throw ValidationException::withMessages(['player_ids' => 'Edit one teammate swap at a time.']);
            }
            if ($otherTeamIds->isNotEmpty()) {
                $otherTeam = $session->teams()->lockForUpdate()->findOrFail($otherTeamIds->first());
                $incoming = $outsideAssignments->pluck('player_id')->map(fn ($id) => (int) $id)->all();
                $displaced = array_values(array_diff($currentIds, $requestedIds));
                if (count($incoming) !== 1 || count($displaced) !== 1) {
                    throw ValidationException::withMessages(['player_ids' => 'A team edit can swap one player between teams at a time.']);
                }
                $otherPlayerIds = $otherTeam->players()->pluck('players.id')->map(fn ($id) => (int) $id)->all();
                $otherPlayerIds = array_values(array_diff($otherPlayerIds, $incoming));
                $otherPlayerIds[] = $displaced[0];
                $team->players()->detach($displaced);
                $otherTeam->players()->detach($incoming);
                $team->players()->sync($requestedIds);
                $otherTeam->players()->sync($otherPlayerIds);
            } else {
                $team->players()->sync($requestedIds);
            }
            $team->update(['name' => $name !== '' ? $name : $team->name]);
            $session->update(['team_assignment_mode' => 'manual']);
            return $team->fresh()->load('players');
        });
    }

    public function rename(PlaySession $session, SessionTeam $team, string $name): SessionTeam
    {
        $this->assertEditable($session);
        $team->update(['name' => $name !== '' ? $name : $team->name]);
        return $team->fresh()->load('players');
    }

    public function delete(PlaySession $session, SessionTeam $team): void
    {
        DB::transaction(function () use ($session, $team) {
            $session = PlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $this->assertEditable($session);
            $this->recordPairingHistory($session, 'remove_team');
            $session->teams()->findOrFail($team->id)->delete();
        });
    }

    public function lock(PlaySession $session): void
    {
        $this->assertEditable($session);
        $checkedInIds = $session->players()->where('checked_in', true)->pluck('id')->all();
        if (count($checkedInIds) % 2 !== 0) {
            throw ValidationException::withMessages(['teams' => 'An odd number of players are checked in. Check in one more player or leave the unmatched player out before locking teams.']);
        }
        $assignedIds = DB::table('session_team_players')
            ->join('session_teams', 'session_teams.id', '=', 'session_team_players.session_team_id')
            ->where('session_teams.play_session_id', $session->id)
            ->pluck('session_team_players.player_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        sort($checkedInIds);
        sort($assignedIds);
        if ($checkedInIds !== $assignedIds) {
            throw ValidationException::withMessages(['teams' => 'Assign every checked-in player to exactly one team before locking.']);
        }
        $session->update(['teams_locked_at' => now()]);
    }

    public function assertEditable(PlaySession $session): void
    {
        if ($session->status !== 'active') {
            throw ValidationException::withMessages(['session' => 'Teams cannot be changed in a completed session.']);
        }
        if ($session->format !== 'tournament' || $session->play_type !== 'doubles') {
            throw ValidationException::withMessages(['session' => 'Team formation is available for doubles tournaments.']);
        }
        if ($session->teams_locked_at || $session->matches()->exists()) {
            throw ValidationException::withMessages(['teams' => 'Teams are locked after the tournament begins.']);
        }
    }

    private function checkedInPlayers(PlaySession $session, array $playerIds)
    {
        $count = count($playerIds);
        $playerIds = array_values(array_unique(array_map('intval', $playerIds)));
        if (count($playerIds) !== $count) {
            throw ValidationException::withMessages(['player_ids' => 'A player can only be assigned once.']);
        }
        $players = $session->players()->whereIn('id', $playerIds)->where('checked_in', true)->get();
        if ($players->count() !== count($playerIds)) {
            throw ValidationException::withMessages(['player_ids' => 'Choose checked-in players from this session.']);
        }

        return $players;
    }

    private function assertPlayersUnassigned(array $playerIds, ?int $exceptTeamId = null): void
    {
        $query = DB::table('session_team_players')->whereIn('player_id', $playerIds);
        if ($exceptTeamId) {
            $query->where('session_team_id', '!=', $exceptTeamId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['player_ids' => 'A player can only belong to one team in this session.']);
        }
    }

    private function recordPairingHistory(PlaySession $session, string $action): void
    {
        $teams = $session->teams()->with('players:id')->orderBy('team_number')->get()
            ->map(fn (SessionTeam $team) => ['team' => $team->name, 'player_ids' => $team->players->pluck('id')->map(fn ($id) => (int) $id)->all()])
            ->all();
        if ($teams === []) return;
        $history = $session->team_pairing_history ?? [];
        $history[] = ['action' => $action, 'teams' => $teams, 'recorded_at' => now()->toIso8601String()];
        $session->update(['team_pairing_history' => $history]);
    }
}
