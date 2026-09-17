<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Livros" da tela TTS: grupos criados pelo usuário para guardar áudios
 * gerados (com título de identificação). Áudios fora de livros não são
 * persistidos — vivem só na sessão do navegador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tts_books', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('tts_book_audios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tts_book_id')->constrained('tts_books')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('audio_path');
            $table->string('engine')->nullable();
            $table->string('voice_name')->nullable();
            $table->string('reference_name')->nullable();
            $table->float('duration_seconds')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tts_book_audios');
        Schema::dropIfExists('tts_books');
    }
};
