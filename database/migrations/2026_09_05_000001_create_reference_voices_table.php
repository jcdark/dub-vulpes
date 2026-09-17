<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vozes de referência (biblioteca do usuário, usadas como timbre-alvo do STS
 * na estratégia TTS+STS) + vínculo opcional por track de áudio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reference_voices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('avatar_path')->nullable();
            $table->string('audio_path');
            $table->timestamps();
        });

        Schema::table('tracks', function (Blueprint $table) {
            $table->foreignId('reference_voice_id')
                ->nullable()
                ->after('voice_id')
                ->constrained('reference_voices')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reference_voice_id');
        });

        Schema::dropIfExists('reference_voices');
    }
};
