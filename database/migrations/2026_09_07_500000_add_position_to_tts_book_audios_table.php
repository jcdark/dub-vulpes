<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ordem manual dos áudios de um livro (drag-drop da tela TTS). Novos áudios
 * entram no fim; a reordenação reescreve a sequência inteira.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tts_book_audios', function (Blueprint $table) {
            $table->unsignedInteger('position')->default(0)->after('duration_seconds');
            $table->index(['tts_book_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::table('tts_book_audios', function (Blueprint $table) {
            $table->dropIndex(['tts_book_id', 'position']);
            $table->dropColumn('position');
        });
    }
};
