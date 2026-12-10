<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('tenant_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('operator');
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id']);
        });

        Schema::create('play_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('status', 20)->default('active');
            $table->uuid('public_token')->unique();
            $table->json('bracket_state')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('play_session_id');
            $table->string('name');
            $table->timestamps();
            $table->index(['tenant_id', 'play_session_id']);
            $table->foreign(['tenant_id', 'play_session_id'])
                ->references(['tenant_id', 'id'])->on('play_sessions')->cascadeOnDelete();
        });

        Schema::create('game_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('play_session_id');
            $table->unsignedInteger('round');
            $table->json('team_a');
            $table->json('team_b');
            $table->string('status', 20)->default('queued');
            $table->unsignedInteger('score_a')->default(0);
            $table->unsignedInteger('score_b')->default(0);
            $table->string('bracket', 20)->nullable();
            $table->string('winner', 10)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'play_session_id', 'round']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'play_session_id'])
                ->references(['tenant_id', 'id'])->on('play_sessions')->cascadeOnDelete();
        });

        Schema::create('score_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('game_match_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('team', 10);
            $table->smallInteger('change');
            $table->unsignedInteger('score_after');
            $table->timestamp('created_at');
            $table->index(['tenant_id', 'game_match_id']);
            $table->foreign(['tenant_id', 'game_match_id'])
                ->references(['tenant_id', 'id'])->on('game_matches')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('score_events');
        Schema::dropIfExists('game_matches');
        Schema::dropIfExists('players');
        Schema::dropIfExists('play_sessions');
        Schema::dropIfExists('tenant_user');
        Schema::dropIfExists('tenants');
    }
};
