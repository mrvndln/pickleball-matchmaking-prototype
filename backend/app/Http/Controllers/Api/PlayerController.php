<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use App\Services\SessionAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlayerController extends Controller
{
    public function __construct(private readonly SessionAuditService $audit) {}

    public function index(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);

        return response()->json($playSession->players()->orderBy('name')->get());
    }

    public function store(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        if ($playSession->status !== 'active') {
            return response()->json(['message' => 'Players cannot be changed in a completed session.'], 409);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'checked_in' => ['sometimes', 'boolean'],
        ]);
        $player = $playSession->players()->create([
            'tenant_id' => $playSession->tenant_id,
            'name' => trim($data['name']),
            'checked_in' => $data['checked_in'] ?? true,
        ]);
        $this->audit->record($playSession, $request->user()?->id, 'player_registered', 'player', $player->id, ['name' => $player->name, 'checked_in' => $player->checked_in]);

        return response()->json($player, 201);
    }

    public function update(Request $request, string $tenant, string $session, string $player): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        if ($playSession->status !== 'active') {
            return response()->json(['message' => 'Players cannot be changed in a completed session.'], 409);
        }
        $playerModel = $playSession->players()->findOrFail($player);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'checked_in' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('checked_in', $data)
            && $data['checked_in'] !== $playerModel->checked_in
            && ($playSession->teams_locked_at || $playSession->matches()->exists())) {
            return response()->json(['message' => 'Check-in is locked after teams are locked or matches begin.'], 409);
        }
        if (($data['checked_in'] ?? null) === false && $playerModel->sessionTeams()->exists()) {
            return response()->json(['message' => 'Remove this player from their team before changing check-in.'], 409);
        }
        $updates = [];
        if (isset($data['name'])) {
            $updates['name'] = trim($data['name']);
        }
        if (array_key_exists('checked_in', $data)) {
            $updates['checked_in'] = $data['checked_in'];
        }
        $playerModel->update($updates);
        if ($updates !== []) $this->audit->record($playSession, $request->user()?->id, 'player_updated', 'player', $playerModel->id, $updates);

        return response()->json($playerModel->fresh());
    }

    public function destroy(Request $request, string $tenant, string $session, string $player): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        if ($playSession->status !== 'active') {
            return response()->json(['message' => 'Players cannot be changed in a completed session.'], 409);
        }
        $playerModel = $playSession->players()->findOrFail($player);
        $isAssigned = $playSession->matches()
            ->where(function ($query) use ($player) {
                $query->whereJsonContains('team_a', (int) $player)->orWhereJsonContains('team_b', (int) $player);
            })->exists();
        if ($isAssigned || $playerModel->sessionTeams()->exists()) {
            return response()->json(['message' => 'This player is assigned to a team or match and cannot be removed.'], 409);
        }
        $this->audit->record($playSession, $request->user()?->id, 'player_removed', 'player', $playerModel->id, ['name' => $playerModel->name]);
        $playerModel->delete();

        return response()->json(['message' => 'Player removed.']);
    }

    private function sessionQuery(Request $request)
    {
        return PlaySession::query()->where('tenant_id', $request->attributes->get('tenant')->id);
    }
}
