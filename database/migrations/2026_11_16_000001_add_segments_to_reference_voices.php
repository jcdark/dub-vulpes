<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Segmentos de uma voz de referência (pedido do dono, 16/11/2026): o clipe
 * é UM arquivo montado por concatenação; o JSON guarda as FAIXAS de tempo
 * [{name, start, end}] de cada material dentro dele — é o que permite o
 * modal de edição remover um áudio específico (re-renderizando o restante).
 * null = voz legada: o arquivo inteiro é um único segmento implícito.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reference_voices', function (Blueprint $table) {
            $table->json('segments')->nullable()->after('audio_path');
        });
    }

    public function down(): void
    {
        Schema::table('reference_voices', function (Blueprint $table) {
            $table->dropColumn('segments');
        });
    }
};
