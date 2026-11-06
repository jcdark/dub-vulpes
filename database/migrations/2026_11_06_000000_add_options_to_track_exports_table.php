<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('track_exports', function (Blueprint $table) {
            // Opções do diálogo "Salvar áudio" (regra do dono, 06/11/2026):
            // format/codec/sample_rate/bitrate/bit_depth — exporta no que o
            // usuário escolheu; a cache de exportação só vale para iguais
            $table->json('options')->nullable()->after('file_path');
        });
    }

    public function down(): void
    {
        Schema::table('track_exports', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
