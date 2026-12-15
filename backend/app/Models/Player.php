<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Player extends Model
{
    protected $fillable = ['tenant_id', 'play_session_id', 'name', 'checked_in'];

    protected function casts(): array
    {
        return ['checked_in' => 'boolean'];
    }

    public function playSession(): BelongsTo
    {
        return $this->belongsTo(PlaySession::class);
    }

    public function sessionTeams(): BelongsToMany
    {
        return $this->belongsToMany(SessionTeam::class, 'session_team_players')->withTimestamps();
    }
}
