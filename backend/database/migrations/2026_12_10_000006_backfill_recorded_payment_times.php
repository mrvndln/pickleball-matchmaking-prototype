<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('subscription_transactions')
            ->where('payment_time_recorded', false)
            ->whereRaw("TIME(paid_at) <> '00:00:00'")
            ->update(['payment_time_recorded' => true]);
    }

    public function down(): void
    {
        // Existing timestamps may contain payment times that cannot be reconstructed if cleared.
    }
};
