<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo de Dublagem de Músicas (covers) — S0 Fundação (docs/MODULO_MUSICAS).
 * A canção é entidade PRÓPRIA, filha de projeto, irmã dos capítulos —
 * NÃO reusa chapters/tracks/track_clips (REGRAS §1). Um áudio por canção:
 * o original enviado e, quando extraído, o stem vocal (Demucs two-stems,
 * etapa S1) — `active_audio_source` escolhe qual deles segue no fluxo de
 * partitura/geração. Nada de música fica no pipeline de dublagem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('songs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name');
            $table->integer('position')->default(0);
            $table->string('original_audio_path')->nullable();
            $table->decimal('original_duration_seconds', 10, 3)->nullable();
            $table->string('vocal_audio_path')->nullable();
            $table->string('instrumental_audio_path')->nullable();
            // Extração de vocal (S1): pending|processing|ready|failed
            $table->string('extract_status')->default('pending');
            $table->text('extract_error')->nullable();
            $table->timestamp('extracted_at')->nullable();
            // original|vocal — qual áudio segue no fluxo (partitura/geração)
            $table->string('active_audio_source')->default('original');
            $table->text('style')->nullable();
            $table->json('last_params')->nullable();
            $table->string('score_abc_path')->nullable();
            // sheetsage|yue2_abc — origem da partitura salva
            $table->string('score_source')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('songs');
    }
};
