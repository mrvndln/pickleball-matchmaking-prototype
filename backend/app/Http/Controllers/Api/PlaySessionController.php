<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlaySessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        return response()->json($tenant->playSessions()->withCount(['players', 'matches'])->latest()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'format' => ['sometimes', 'required', 'in:tournament,open_play'],
            'play_type' => ['sometimes', 'required', 'in:singles,doubles'],
        ]);

        $session = $tenant->playSessions()->create([
            'name' => $data['name'],
            'status' => 'active',
            'format' => $data['format'] ?? 'tournament',
            'play_type' => $data['play_type'] ?? 'doubles',
            'public_token' => Str::uuid(),
            'started_at' => now(),
        ]);

        return response()->json($session, 201);
    }

    public function show(Request $request, string $tenant, string $session): JsonResponse
    {
        return response()->json($this->sessionQuery($request)->with(['players', 'matches'])->findOrFail($session));
    }

    public function update(Request $request, string $tenant, string $session): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'status' => ['sometimes', 'required', 'in:active,completed'],
            'format' => ['sometimes', 'required', 'in:tournament,open_play'],
            'play_type' => ['sometimes', 'required', 'in:singles,doubles'],
        ]);

        return DB::transaction(function () use ($request, $session, $data) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($playSession->status === 'completed' && ($data['status'] ?? null) === 'active') {
                return response()->json(['message' => 'Completed sessions cannot be reopened.'], 409);
            }
            $settingsChanged = ($data['format'] ?? $playSession->format) !== $playSession->format
                || ($data['play_type'] ?? $playSession->play_type) !== $playSession->play_type;
            if ($settingsChanged && $playSession->matches()->exists()) {
                return response()->json(['message' => 'Session format and game type cannot be changed after matches have been generated.'], 409);
            }

            if (($data['status'] ?? null) === 'completed') {
                if ($playSession->matches()->where('status', 'ongoing')->exists()) {
                    return response()->json(['message' => 'End all ongoing matches before completing this session.'], 409);
                }
                $data['completed_at'] = now();
            }

            $playSession->update($data);

            return response()->json($playSession->fresh());
        });
    }

    public function restart(Request $request, string $tenant, string $session): JsonResponse
    {
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:120']]);
        $tenantModel = $request->attributes->get('tenant');

        return DB::transaction(function () use ($request, $session, $tenantModel, $data) {
            $current = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if ($current->status !== 'active') {
                return response()->json(['message' => 'This session is already closed.'], 409);
            }
            if ($current->matches()->where('status', 'ongoing')->exists()) {
                return response()->json(['message' => 'End all ongoing matches before completing this session.'], 409);
            }

            $current->update(['status' => 'completed', 'completed_at' => now()]);
            $next = $tenantModel->playSessions()->create([
                'name' => $data['name'] ?? 'Open Play',
                'status' => 'active',
                'format' => $current->format,
                'play_type' => $current->play_type,
                'public_token' => Str::uuid(),
                'started_at' => now(),
            ]);

            return response()->json([
                'closed_session' => $current->fresh(),
                'session' => $next,
            ], 201);
        });
    }

    private function sessionQuery(Request $request)
    {
        return PlaySession::query()->where('tenant_id', $request->attributes->get('tenant')->id);
    }
}
