<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlayerController extends Controller
{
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
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $player = $playSession->players()->create([
            'tenant_id' => $playSession->tenant_id,
            'name' => trim($data['name']),
        ]);

        return response()->json($player, 201);
    }

    public function update(Request $request, string $tenant, string $session, string $player): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        if ($playSession->status !== 'active') {
            return response()->json(['message' => 'Players cannot be changed in a completed session.'], 409);
        }
        $playerModel = $playSession->players()->findOrFail($player);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $playerModel->update(['name' => trim($data['name'])]);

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
        if ($isAssigned) {
            return response()->json(['message' => 'This player is part of a match and cannot be removed.'], 409);
        }
        $playerModel->delete();

        return response()->json(['message' => 'Player removed.']);
    }

    private function sessionQuery(Request $request)
    {
        return PlaySession::query()->where('tenant_id', $request->attributes->get('tenant')->id);
    }
}
