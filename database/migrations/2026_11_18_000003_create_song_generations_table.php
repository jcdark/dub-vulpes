<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uma linha da coluna de resultados do estúdio (etapa S3): um áudio por
 * geração (YuE2 hoje; `engine` já comporta futuros motores da categoria
 * Sing, ex. ACE-Step — decisão do dono em 19/11/2026). `params` guarda o
 * snapshot COMPLETO dos parâmetros usados (reprodutibilidade — mesma seed +
 * mesmos params ⇒ resultado comparável). A rota "voz do sistema" (S7) usa a
 * MESMA tabela com engine='system_voice'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('song_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('song_id')->constrained('songs')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->string('engine')->default('yue2');
            // pending|processing|ready|failed (máquina de estados — GUIA §11)
            $table->string('status')->default('pending');
            $table->string('stage')->nullable();
            $table->json('steps')->nullable();
            $table->json('params');
            $table->string('lyrics_txt_path')->nullable();
            $table->string('abc_path')->nullable();
            $table->string('audio_path')->nullable();
            $table->string('name')->nullable();
            $table->decimal('duration_seconds', 10, 3)->nullable();
            $table->boolean('is_favorite')->default(false);
            $table->text('error')->nullable();
            $table->text('warning')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('song_id');
            $table->index(['song_id', 'is_favorite']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('song_generations');
    }
};
