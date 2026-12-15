<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\SessionAuditService;

class PlaySessionController extends Controller
{
    public function __construct(private readonly SessionAuditService $audit) {}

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
            'tournament_format' => ['sometimes', 'required', 'in:single_elimination,double_elimination,round_robin,swiss,group_knockout'],
            'team_assignment_mode' => ['sometimes', 'required', 'in:random,manual'],
            'tournament_settings' => ['sometimes', 'array'],
            'tournament_settings.round_robin_type' => ['sometimes', 'in:full,mini,double'],
            'tournament_settings.matches_per_competitor' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'tournament_settings.number_of_rounds' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'tournament_settings.initial_pairing' => ['sometimes', 'in:random,seeded'],
            'tournament_settings.swiss_tiebreaker' => ['sometimes', 'in:buchholz,point_differential'],
            'tournament_settings.number_of_groups' => ['sometimes', 'integer', 'min:2', 'max:16'],
            'tournament_settings.qualifiers_per_group' => ['sometimes', 'integer', 'min:1', 'max:16'],
            'tournament_settings.group_round_robin_type' => ['sometimes', 'in:full,mini'],
            'tournament_settings.group_matches_per_competitor' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'tournament_settings.group_assignment_mode' => ['sometimes', 'in:random,manual'],
            'tournament_settings.manual_group_assignments' => ['sometimes', 'array'],
            'tournament_settings.points_per_game' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:99'],
            'tournament_settings.win_by_two' => ['sometimes', 'boolean'],
            'tournament_settings.best_of' => ['sometimes', 'integer', 'in:1,3,5'],
            'tournament_settings.playoff_qualifiers' => ['sometimes', 'integer', 'min:0', 'max:32'],
            'tournament_settings.third_place_match' => ['sometimes', 'boolean'],
        ]);

        $session = $tenant->playSessions()->create([
            'name' => $data['name'],
            'status' => 'active',
            'format' => $data['format'] ?? 'tournament',
            'play_type' => $data['play_type'] ?? 'doubles',
            'tournament_format' => $data['tournament_format'] ?? 'double_elimination',
            'team_assignment_mode' => $data['team_assignment_mode'] ?? 'random',
            'tournament_settings' => $data['tournament_settings'] ?? [],
            'public_token' => Str::uuid(),
            'started_at' => now(),
        ]);
        $this->audit->record($session, $request->user()?->id, 'session_created', 'session', $session->id, [
            'format' => $session->format, 'play_type' => $session->play_type,
            'tournament_format' => $session->tournament_format,
        ]);

        return response()->json($session, 201);
    }

    public function show(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = $this->sessionQuery($request)
            ->with([
                'players',
                'matches.court',
                'matches.games',
                'teams.players:id,name,checked_in',
                'courts' => fn ($query) => $query->withCount(['matches as active_matches_count' => fn ($matches) => $matches->whereIn('status', ['queued', 'ongoing'])]),
            ])
            ->findOrFail($session);
        $membership = $request->attributes->get('tenant')->users()->whereKey($request->user()->id)->first();
        $role = $membership?->pivot?->role;
        return response()->json([...$playSession->toArray(), 'can_correct_results' => in_array($role, ['owner', 'admin'], true)]);
    }

    public function update(Request $request, string $tenant, string $session): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'status' => ['sometimes', 'required', 'in:active,completed'],
            'format' => ['sometimes', 'required', 'in:tournament,open_play'],
            'play_type' => ['sometimes', 'required', 'in:singles,doubles'],
            'tournament_format' => ['sometimes', 'required', 'in:single_elimination,double_elimination,round_robin,swiss,group_knockout'],
            'team_assignment_mode' => ['sometimes', 'required', 'in:random,manual'],
            'tournament_settings' => ['sometimes', 'array'],
            'tournament_settings.round_robin_type' => ['sometimes', 'in:full,mini,double'],
            'tournament_settings.matches_per_competitor' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'tournament_settings.number_of_rounds' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'tournament_settings.initial_pairing' => ['sometimes', 'in:random,seeded'],
            'tournament_settings.swiss_tiebreaker' => ['sometimes', 'in:buchholz,point_differential'],
            'tournament_settings.number_of_groups' => ['sometimes', 'integer', 'min:2', 'max:16'],
            'tournament_settings.qualifiers_per_group' => ['sometimes', 'integer', 'min:1', 'max:16'],
            'tournament_settings.group_round_robin_type' => ['sometimes', 'in:full,mini'],
            'tournament_settings.group_matches_per_competitor' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'tournament_settings.group_assignment_mode' => ['sometimes', 'in:random,manual'],
            'tournament_settings.manual_group_assignments' => ['sometimes', 'array'],
            'tournament_settings.points_per_game' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:99'],
            'tournament_settings.win_by_two' => ['sometimes', 'boolean'],
            'tournament_settings.best_of' => ['sometimes', 'integer', 'in:1,3,5'],
            'tournament_settings.playoff_qualifiers' => ['sometimes', 'integer', 'min:0', 'max:32'],
            'tournament_settings.third_place_match' => ['sometimes', 'boolean'],
        ]);

        return DB::transaction(function () use ($request, $session, $data) {
            $playSession = $this->sessionQuery($request)->lockForUpdate()->findOrFail($session);
            if (isset($data['tournament_settings'])) {
                $data['tournament_settings'] = array_replace($playSession->tournament_settings ?? [], $data['tournament_settings']);
            }
            if ($playSession->status === 'completed' && ($data['status'] ?? null) === 'active') {
                return response()->json(['message' => 'Completed sessions cannot be reopened.'], 409);
            }
            $structureChanged = ($data['format'] ?? $playSession->format) !== $playSession->format
                || ($data['play_type'] ?? $playSession->play_type) !== $playSession->play_type
                || ($data['tournament_format'] ?? $playSession->tournament_format) !== $playSession->tournament_format
                || ($data['team_assignment_mode'] ?? $playSession->team_assignment_mode) !== $playSession->team_assignment_mode;
            if ($structureChanged && ($playSession->matches()->exists() || $playSession->teams_locked_at)) {
                return response()->json(['message' => 'Session and tournament settings cannot be changed after teams are locked or matches are generated.'], 409);
            }
            if (isset($data['tournament_settings']) && $playSession->matches()->exists()) {
                return response()->json(['message' => 'Tournament rules cannot be changed after matches are generated.'], 409);
            }

            if (($data['status'] ?? null) === 'completed') {
                if ($playSession->matches()->where('status', 'ongoing')->exists()) {
                    return response()->json(['message' => 'End all ongoing matches before completing this session.'], 409);
                }
                $data['completed_at'] = now();
            }

            $playSession->update($data);
            if ($data !== []) $this->audit->record($playSession, $request->user()?->id, 'session_updated', 'session', $playSession->id, $data);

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
            $this->audit->record($current, $request->user()?->id, 'session_closed', 'session', $current->id);
            $next = $tenantModel->playSessions()->create([
                'name' => $data['name'] ?? 'Open Play',
                'status' => 'active',
                'format' => $current->format,
                'play_type' => $current->play_type,
                'tournament_format' => $current->tournament_format,
                'team_assignment_mode' => $current->team_assignment_mode,
                'tournament_settings' => $current->tournament_settings,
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
