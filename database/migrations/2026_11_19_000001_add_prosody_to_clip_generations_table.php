<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            // Prosódia do modal "Gerar Áudio" (regra do dono, 19/11/2026):
            // velocidade (API do Fish, 0.5–2.0) e tom em semitons (−12..+12,
            // aplicado pós-geração — a API do Fish não tem pitch).
            // null = padrão da engine (1.0 / 0)
            $table->decimal('speed', 3, 2)->nullable()->after('model');
            $table->decimal('pitch', 4, 1)->nullable()->after('speed');
        });
    }

    public function down(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            $table->dropColumn(['speed', 'pitch']);
        });
    }
};
