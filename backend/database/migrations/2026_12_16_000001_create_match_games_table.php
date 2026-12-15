<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_games', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_match_id')->constrained('game_matches')->cascadeOnDelete();
            $table->unsignedSmallInteger('game_number');
            $table->unsignedSmallInteger('score_a');
            $table->unsignedSmallInteger('score_b');
            $table->string('winner', 8);
            $table->timestamps();
            $table->unique(['game_match_id', 'game_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_games');
    }
};
