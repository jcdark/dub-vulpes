<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            // Modelo de geração escolhido no modal (regra do dono, 05/11/2026):
            // só para Fish Audio — s2-pro / s2.1-pro / s2.1-pro-free / drama-3.
            // null = usa o modelo salvo nas configurações do usuário
            $table->string('model')->nullable()->after('style');
        });
    }

    public function down(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            $table->dropColumn('model');
        });
    }
};
