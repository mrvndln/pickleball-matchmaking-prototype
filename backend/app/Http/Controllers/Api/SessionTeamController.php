<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use App\Services\TeamFormationService;
use App\Services\SessionAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SessionTeamController extends Controller
{
    public function __construct(private readonly TeamFormationService $teamFormation, private readonly SessionAuditService $audit) {}

    public function index(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);

        return response()->json([
            'locked_at' => $playSession->teams_locked_at,
            'teams' => $playSession->teams()->with('players:id,name,checked_in')->orderBy('team_number')->get(),
            'unassigned_players' => $playSession->players()
                ->where('checked_in', true)
                ->whereDoesntHave('sessionTeams')
                ->orderBy('name')
                ->get(['id', 'name', 'checked_in']),
        ]);
    }

    public function shuffle(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        $this->teamFormation->shuffle($playSession);
        $this->audit->record($playSession, $request->user()?->id, 'teams_shuffled', 'teams', null, ['pairing_history_entries' => count($playSession->fresh()->team_pairing_history ?? [])]);

        return $this->index($request, $tenant, $session);
    }

    public function store(Request $request, string $tenant, string $session): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'player_ids' => ['required', 'array', 'size:2'],
            'player_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        $team = $this->teamFormation->create($playSession, $data['name'] ?? '', $data['player_ids']);
        $this->audit->record($playSession, $request->user()?->id, 'team_created', 'team', $team->id, ['player_ids' => $data['player_ids'], 'name' => $team->name]);

        return response()->json($team, 201);
    }

    public function update(Request $request, string $tenant, string $session, string $team): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'player_ids' => ['sometimes', 'array', 'size:2'],
            'player_ids.*' => ['integer', 'distinct'],
        ]);
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        $teamModel = $playSession->teams()->findOrFail($team);
        if (! array_key_exists('player_ids', $data)) {
            $teamModel = $this->teamFormation->rename($playSession, $teamModel, $data['name'] ?? $teamModel->name);
            $this->audit->record($playSession, $request->user()?->id, 'team_renamed', 'team', $teamModel->id, ['name' => $teamModel->name]);
            return response()->json($teamModel);
        }
        $teamModel = $this->teamFormation->update(
            $playSession,
            $teamModel,
            $data['name'] ?? $teamModel->name,
            $data['player_ids'],
        );
        $this->audit->record($playSession, $request->user()?->id, 'team_edited', 'team', $teamModel->id, ['player_ids' => $data['player_ids'], 'name' => $teamModel->name]);

        return response()->json($teamModel);
    }

    public function destroy(Request $request, string $tenant, string $session, string $team): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        $teamModel = $playSession->teams()->findOrFail($team);
        $this->teamFormation->delete($playSession, $teamModel);
        $this->audit->record($playSession, $request->user()?->id, 'team_removed', 'team', (int) $team);

        return response()->json(['message' => 'Team removed.']);
    }

    public function lock(Request $request, string $tenant, string $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            $this->teamFormation->lock($playSession);
            $this->audit->record($playSession, $request->user()?->id, 'teams_locked', 'teams', null, ['team_count' => $playSession->teams()->count()]);

            return response()->json([
                'session' => $playSession->fresh(),
                'teams' => $playSession->teams()->with('players:id,name,checked_in')->orderBy('team_number')->get(),
            ]);
        });
    }

    private function sessionQuery(Request $request)
    {
        return PlaySession::query()->where('tenant_id', $request->attributes->get('tenant')->id);
    }
}
