<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlaySession extends Model
{
    protected $fillable = ['tenant_id', 'name', 'status', 'format', 'play_type', 'tournament_format', 'team_assignment_mode', 'tournament_settings', 'teams_locked_at', 'team_pairing_history', 'public_token', 'bracket_state', 'started_at', 'completed_at'];

    protected function casts(): array
    {
        return [
            'bracket_state' => 'array',
            'tournament_settings' => 'array',
            'team_pairing_history' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'teams_locked_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function players(): HasMany
    {
        return $this->hasMany(Player::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(GameMatch::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(SessionTeam::class);
    }

    public function courts(): HasMany
    {
        return $this->hasMany(SessionCourt::class);
    }
}
