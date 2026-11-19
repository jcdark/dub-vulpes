<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grade de letra da canção (etapa S2): um verso = uma linha, com coluna
 * Romaji (original) e pt-BR (a que vai para a produção). `section_tag`
 * espelha a estrutura da música (verse|pre-chorus|chorus|bridge|outro) e
 * alimenta o letra_ptbr.txt montado pelo LyricsBuilder. `moras`/`syllables`
 * existem no banco mas ficam sem automação nesta fase (edição manual
 * opcional).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('song_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('song_id')->constrained('songs')->cascadeOnDelete();
            $table->integer('position');
            $table->text('romaji')->nullable();
            $table->text('lyrics_pt');
            $table->string('section_tag')->nullable();
            $table->integer('moras')->nullable();
            $table->integer('syllables')->nullable();
            $table->timestamps();

            $table->index(['song_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('song_lines');
    }
};
