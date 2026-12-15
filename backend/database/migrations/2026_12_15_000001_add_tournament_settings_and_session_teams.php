<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('play_sessions', function (Blueprint $table) {
            $table->string('tournament_format', 32)->default('double_elimination')->after('play_type');
            $table->string('team_assignment_mode', 16)->default('random')->after('tournament_format');
            $table->json('tournament_settings')->nullable()->after('team_assignment_mode');
            $table->timestamp('teams_locked_at')->nullable()->after('tournament_settings');
            $table->json('team_pairing_history')->nullable()->after('teams_locked_at');
        });

        Schema::table('players', function (Blueprint $table) {
            $table->boolean('checked_in')->default(true)->after('name');
        });

        Schema::create('session_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('play_session_id');
            $table->string('name', 80);
            $table->unsignedInteger('team_number');
            $table->timestamps();
            $table->unique(['tenant_id', 'play_session_id', 'team_number']);
            $table->foreign(['tenant_id', 'play_session_id'])
                ->references(['tenant_id', 'id'])->on('play_sessions')->cascadeOnDelete();
        });

        Schema::create('session_team_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_team_id')->constrained('session_teams')->cascadeOnDelete();
            $table->foreignId('player_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_team_players');
        Schema::dropIfExists('session_teams');
        Schema::table('players', function (Blueprint $table) {
            $table->dropColumn('checked_in');
        });
        Schema::table('play_sessions', function (Blueprint $table) {
            $table->dropColumn(['tournament_format', 'team_assignment_mode', 'tournament_settings', 'teams_locked_at', 'team_pairing_history']);
        });
    }
};
