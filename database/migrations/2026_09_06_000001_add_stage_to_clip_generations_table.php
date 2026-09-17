<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estágio da geração (tts | sts) para o modal de passos do Editor: com a
 * estratégia híbrida o usuário vê "1. gerando áudio com X → 2. sobrepondo
 * voz com Y" em vez de um processing genérico.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            $table->string('stage')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            $table->dropColumn('stage');
        });
    }
};
