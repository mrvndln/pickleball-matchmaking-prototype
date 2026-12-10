<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionTransaction extends Model
{
    protected $fillable = [
        'tenant_id',
        'subscription_plan_id',
        'confirmed_by',
        'club_name',
        'owner_email',
        'plan_name',
        'amount',
        'currency',
        'payment_method',
        'reference',
        'paid_at',
        'payment_time_recorded',
        'period_starts_at',
        'period_ends_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'payment_time_recorded' => 'boolean',
            'period_starts_at' => 'datetime',
            'period_ends_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function hasRecordedPaymentTime(): bool
    {
        return $this->payment_time_recorded || $this->paid_at->format('H:i:s') !== '00:00:00';
    }
}
