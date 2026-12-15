<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GameMatch;
use App\Models\PlaySession;
use App\Models\SessionCourt;
use App\Services\SessionAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CourtController extends Controller
{
    public function __construct(private readonly SessionAuditService $audit) {}

    public function index(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        return response()->json($playSession->courts()->withCount(['matches as active_matches_count' => fn ($query) => $query->whereIn('status', ['queued', 'ongoing'])])->orderBy('id')->get());
    }

    public function store(Request $request, string $tenant, string $session): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        $court = $playSession->courts()->create(['tenant_id' => $playSession->tenant_id, 'name' => trim($data['name'])]);
        $this->audit->record($playSession, $request->user()?->id, 'court_created', 'court', $court->id, ['name' => $court->name]);
        return response()->json($court, 201);
    }

    public function update(Request $request, string $tenant, string $session, string $court): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'is_available' => ['sometimes', 'boolean'],
        ]);
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        $court = $playSession->courts()->findOrFail($court);
        $court->update($data);
        $this->audit->record($playSession, $request->user()?->id, 'court_updated', 'court', $court->id, $data);
        return response()->json($court->fresh());
    }

    public function destroy(Request $request, string $tenant, string $session, string $court): JsonResponse
    {
        $playSession = $this->sessionQuery($request)->findOrFail($session);
        $court = $playSession->courts()->findOrFail($court);
        if ($court->matches()->where('status', 'ongoing')->exists()) {
            return response()->json(['message' => 'A court assigned to an ongoing match cannot be removed.'], 409);
        }
        $court->matches()->update(['court_id' => null]);
        $court->delete();
        $this->audit->record($playSession, $request->user()?->id, 'court_removed', 'court', (int) $court->id, ['name' => $court->name]);
        return response()->json(['deleted' => true]);
    }

    public function schedule(Request $request, string $tenant, string $session, string $match): JsonResponse
    {
        $data = $request->validate([
            'court_id' => ['sometimes', 'nullable', 'integer'],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'estimated_duration_minutes' => ['sometimes', 'integer', 'min:5', 'max:240'],
        ]);

        return DB::transaction(function () use ($request, $session, $match, $data) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            $game = $playSession->matches()->lockForUpdate()->findOrFail($match);
            $courtId = array_key_exists('court_id', $data) ? $data['court_id'] : $game->court_id;
            if ($courtId !== null) {
                $court = $playSession->courts()->lockForUpdate()->findOrFail($courtId);
                if (! $court->is_available) {
                    return response()->json(['message' => 'This court is marked unavailable.'], 422);
                }
                $start = isset($data['scheduled_at']) ? now()->parse($data['scheduled_at']) : null;
                $duration = (int) ($data['estimated_duration_minutes'] ?? $game->estimated_duration_minutes ?? 30);
                $conflict = $court->matches()->where('id', '!=', $game->id)
                    ->whereIn('status', ['queued', 'ongoing'])
                    ->get(['id', 'status', 'scheduled_at', 'estimated_duration_minutes'])
                    ->contains(function (GameMatch $existing) use ($start, $duration) {
                        if ($existing->status === 'ongoing' && $existing->scheduled_at === null) return true;
                        if (! $start || ! $existing->scheduled_at) return false;
                        $end = $start->copy()->addMinutes($duration);
                        $existingEnd = $existing->scheduled_at->copy()->addMinutes($existing->estimated_duration_minutes ?? 30);
                        return $start->lt($existingEnd) && $existing->scheduled_at->lt($end);
                    });
                if ($conflict) {
                    return response()->json(['message' => 'This court already has a match during that time.'], 409);
                }
            }
            $game->update($data);
            $this->audit->record($playSession, $request->user()?->id, 'match_schedule_updated', 'match', $game->id, $data);
            return response()->json($game->fresh()->load('court'));
        });
    }

    public function autoAssign(Request $request, string $tenant, string $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            $courts = $playSession->courts()->where('is_available', true)->orderBy('id')->get();
            if ($courts->isEmpty()) {
                return response()->json(['message' => 'Add an available court before automatic assignment.'], 409);
            }
            $queued = $playSession->matches()->where('status', 'queued')->whereNull('court_id')->orderBy('round')->orderBy('id')->get();
            $assigned = [];
            foreach ($queued as $game) {
                $court = $courts->sortBy(fn (SessionCourt $candidate) => $candidate->matches()->whereIn('status', ['queued', 'ongoing'])->count())->first();
                $game->update(['court_id' => $court->id]);
                $assigned[] = $game->fresh()->load('court');
            }
            if ($assigned !== []) $this->audit->record($playSession, $request->user()?->id, 'courts_auto_assigned', 'matches', null, ['match_ids' => array_map(fn ($match) => $match->id, $assigned)]);
            return response()->json(['assigned' => $assigned, 'count' => count($assigned)]);
        });
    }

    private function sessionQuery(Request $request)
    {
        return PlaySession::query()->where('tenant_id', $request->attributes->get('tenant')->id);
    }
}
