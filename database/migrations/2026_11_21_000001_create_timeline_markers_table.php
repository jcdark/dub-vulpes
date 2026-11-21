<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Marcadores da timeline do editor (pedido do dono, 20/11/2026):
        // ponto nomeado no tempo do capítulo, desenhado como linha azul
        // ponta a ponta (a vermelha é o playhead)
        Schema::create('timeline_markers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('time', 10, 3);
            $table->string('name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timeline_markers');
    }
};
