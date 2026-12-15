<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SessionCourt extends Model
{
    protected $fillable = ['tenant_id', 'play_session_id', 'name', 'is_available'];

    protected function casts(): array
    {
        return ['is_available' => 'boolean'];
    }

    public function playSession(): BelongsTo
    {
        return $this->belongsTo(PlaySession::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(GameMatch::class, 'court_id');
    }
}
