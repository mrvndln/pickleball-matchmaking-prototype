<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('play_session_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 80);
            $table->string('entity_type', 40)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['tenant_id', 'play_session_id'])
                ->references(['tenant_id', 'id'])->on('play_sessions')->cascadeOnDelete();
            $table->index(['tenant_id', 'play_session_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_audit_logs');
    }
};
