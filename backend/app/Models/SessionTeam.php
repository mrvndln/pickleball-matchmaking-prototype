<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SessionTeam extends Model
{
    protected $fillable = ['tenant_id', 'play_session_id', 'name', 'team_number'];

    public function playSession(): BelongsTo
    {
        return $this->belongsTo(PlaySession::class);
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'session_team_players')->withTimestamps();
    }
}
