<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'subscription_plan',
        'subscription_plan_id',
        'subscription_amount',
        'subscription_interval',
        'subscription_interval_count',
        'subscription_ends_at',
        'subscription_status',
        'trial_ends_at',
    ];

    protected function casts(): array
    {
        return [
            'trial_ends_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
            'subscription_amount' => 'decimal:2',
            'subscription_interval_count' => 'integer',
        ];
    }

    public function getEffectiveSubscriptionStatusAttribute(): string
    {
        if ($this->subscription_status === 'trial'
            && (! $this->trial_ends_at || $this->trial_ends_at->lessThanOrEqualTo(now()))) {
            return 'expired';
        }

        if ($this->subscription_status === 'active'
            && $this->subscription_ends_at
            && $this->subscription_ends_at->lessThanOrEqualTo(now())) {
            return 'expired';
        }

        return $this->subscription_status;
    }

    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    public function playSessions(): HasMany
    {
        return $this->hasMany(PlaySession::class);
    }

    public function subscriptionTransactions(): HasMany
    {
        return $this->hasMany(SubscriptionTransaction::class);
    }
}
