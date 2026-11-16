<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O histórico arquivos o estado atual do clip antes de uma nova geração.
 * Clips de áudio IMPORTADOS (dados migrados) não têm voz nem data de
 * geração — o generated_at deles é null e a coluna NOT NULL rejeitava o
 * arquivamento no PostgreSQL ("null value in column generated_at").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('track_clip_histories', function (Blueprint $table) {
            $table->timestamp('generated_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('track_clip_histories', function (Blueprint $table) {
            $table->timestamp('generated_at')->change();
        });
    }
};
