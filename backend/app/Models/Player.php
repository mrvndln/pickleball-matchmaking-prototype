<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Player extends Model
{
    protected $fillable = ['tenant_id', 'play_session_id', 'name'];

    public function playSession(): BelongsTo
    {
        return $this->belongsTo(PlaySession::class);
    }
}
