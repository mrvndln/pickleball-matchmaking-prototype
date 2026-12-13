<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->decimal('price', 10, 2);
            $table->string('interval', 20);
            $table->unsignedSmallInteger('interval_count')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active', 'price']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->foreignId('subscription_plan_id')->nullable()->after('subscription_plan')
                ->constrained('subscription_plans')->nullOnDelete();
            $table->decimal('subscription_amount', 10, 2)->nullable();
            $table->string('subscription_interval', 20)->nullable();
            $table->unsignedSmallInteger('subscription_interval_count')->nullable();
            $table->timestamp('subscription_ends_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subscription_plan_id');
            $table->dropColumn([
                'subscription_amount',
                'subscription_interval',
                'subscription_interval_count',
                'subscription_ends_at',
            ]);
        });

        Schema::dropIfExists('subscription_plans');
    }
};
