<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tts_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('engine');
            $table->foreignId('voice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reference_voice_id')->nullable()->constrained('reference_voices')->nullOnDelete();
            $table->text('text');
            // queued|loading|processing|ready|failed
            $table->string('status')->default('queued');
            // eject|load|tts|sts (etapa atual do plano em `steps`)
            $table->string('stage')->nullable();
            // Plano de execução calculado no início do job: cada etapa só
            // entra quando é necessária (ejeção/carga/modelo/STS)
            $table->json('steps')->nullable();
            $table->text('error')->nullable();
            // Áudio gerado em storage/app/tmp — entregue em base64 UMA vez
            // no endpoint de status e apagado em seguida (áudio da tela TTS
            // não é persistido: só vira arquivo quando salvo em um livro)
            $table->string('audio_path')->nullable();
            $table->string('filename')->nullable();
            $table->string('reference_name')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tts_generations');
    }
};
