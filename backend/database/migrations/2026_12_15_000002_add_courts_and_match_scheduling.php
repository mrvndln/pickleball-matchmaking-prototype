<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_courts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('play_session_id');
            $table->string('name', 80);
            $table->boolean('is_available')->default(true);
            $table->timestamps();
            $table->unique(['play_session_id', 'name']);
            $table->foreign(['tenant_id', 'play_session_id'])
                ->references(['tenant_id', 'id'])->on('play_sessions')->cascadeOnDelete();
        });

        Schema::table('game_matches', function (Blueprint $table) {
            $table->foreignId('court_id')->nullable()->constrained('session_courts')->nullOnDelete();
            $table->timestamp('scheduled_at')->nullable();
            $table->unsignedSmallInteger('estimated_duration_minutes')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('game_matches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('court_id');
            $table->dropColumn(['scheduled_at', 'estimated_duration_minutes']);
        });
        Schema::dropIfExists('session_courts');
    }
};
