<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calibração de inferência STS ATRELADA À VOZ DE REFERÊNCIA (regra do dono,
 * 16/11/2026 — substitui a ideia de preferência por usuário): cada voz de
 * referência pode ter UMA configuração POR motor de conversão (seed_vc,
 * chatterbox_vc e qualquer engine futura em config/engines.php → sts).
 * `params` guarda somente as chaves do param_schema da engine (StsParams
 * valida/clampa); ausência de linha = usar os padrões da config.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reference_voice_sts_params', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reference_voice_id')->constrained('reference_voices')->cascadeOnDelete();
            $table->string('engine');
            $table->json('params');
            $table->timestamps();

            $table->unique(['reference_voice_id', 'engine']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reference_voice_sts_params');
    }
};
