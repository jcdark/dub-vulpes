<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            // Plano de execução calculado no início do job (tela TTS e
            // editor): cada etapa — ejeção/carga de modelo, TTS, STS — só
            // entra quando é necessária; a UI renderiza no modal de progresso
            $table->json('steps')->nullable()->after('stage');
        });
    }

    public function down(): void
    {
        Schema::table('clip_generations', function (Blueprint $table) {
            $table->dropColumn('steps');
        });
    }
};
