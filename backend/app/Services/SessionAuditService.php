<?php

namespace App\Services;

use App\Models\PlaySession;
use Illuminate\Support\Facades\DB;

class SessionAuditService
{
    public function record(PlaySession $session, ?int $userId, string $action, ?string $entityType = null, ?int $entityId = null, array $details = []): void
    {
        DB::table('session_audit_logs')->insert([
            'tenant_id' => $session->tenant_id,
            'play_session_id' => $session->id,
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
