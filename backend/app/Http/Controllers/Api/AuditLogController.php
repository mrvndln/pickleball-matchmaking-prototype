<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditLogController extends Controller
{
    public function index(Request $request, string $tenant, string $session): JsonResponse
    {
        $playSession = PlaySession::query()
            ->where('tenant_id', $request->attributes->get('tenant')->id)
            ->findOrFail($session);
        $rows = DB::table('session_audit_logs')->leftJoin('users', 'users.id', '=', 'session_audit_logs.user_id')
            ->where('session_audit_logs.tenant_id', $playSession->tenant_id)
            ->where('session_audit_logs.play_session_id', $playSession->id)
            ->orderByDesc('session_audit_logs.id')->limit(500)
            ->get(['session_audit_logs.id', 'session_audit_logs.action', 'session_audit_logs.entity_type', 'session_audit_logs.entity_id', 'session_audit_logs.details', 'session_audit_logs.created_at', 'users.name as user_name'])
            ->map(function ($row) {
                $row->details = $row->details ? json_decode($row->details, true) : [];
                return $row;
            });
        return response()->json($rows);
    }
}
