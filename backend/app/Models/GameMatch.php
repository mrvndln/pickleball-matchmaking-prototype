<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameMatch extends Model
{
    protected $fillable = [
        'tenant_id',
        'play_session_id',
        'round',
        'team_a',
        'team_b',
        'status',
        'score_a',
        'score_b',
        'bracket',
        'winner',
        'started_at',
        'completed_at',
        'duration_seconds',
        'court_id',
        'scheduled_at',
        'estimated_duration_minutes',
        'completion_type',
        'result_note',
    ];

    protected function casts(): array
    {
        return [
            'team_a' => 'array',
            'team_b' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'scheduled_at' => 'datetime',
        ];
    }

    public function playSession(): BelongsTo
    {
        return $this->belongsTo(PlaySession::class);
    }

    public function scoreEvents(): HasMany
    {
        return $this->hasMany(ScoreEvent::class);
    }

    public function games(): HasMany
    {
        return $this->hasMany(MatchGame::class, 'game_match_id')->orderBy('game_number');
    }

    public function court(): BelongsTo
    {
        return $this->belongsTo(SessionCourt::class, 'court_id');
    }
}
