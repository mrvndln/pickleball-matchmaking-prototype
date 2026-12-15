<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use App\Services\StandingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StandingsController extends Controller
{
    public function __construct(private readonly StandingsService $standings) {}

    public function index(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = PlaySession::query()
            ->where('tenant_id', $request->attributes->get('tenant')->id)
            ->findOrFail($session);

        return response()->json($this->standings->forSession($playSession));
    }
}
