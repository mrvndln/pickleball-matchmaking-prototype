<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subscription_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('club_name', 120);
            $table->string('owner_email')->nullable();
            $table->string('plan_name', 80);
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('PHP');
            $table->string('payment_method', 30);
            $table->string('reference', 120)->nullable();
            $table->dateTime('paid_at');
            $table->dateTime('period_starts_at');
            $table->dateTime('period_ends_at');
            $table->timestamps();

            $table->index(['paid_at', 'subscription_plan_id']);
            $table->index(['club_name', 'owner_email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_transactions');
    }
};
