<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O generated_at volta a ser NOT NULL (decisão do dono, 15/11/2026): todo
 * histórico deve ter a data em que o material entrou na base local — os
 * clips importados não têm timestamps, então o ClipHistory::archive
 * preenche com a data corrente (a data da migração) em vez de gravar null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('track_clip_histories', function (Blueprint $table) {
            $table->timestamp('generated_at')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('track_clip_histories', function (Blueprint $table) {
            $table->timestamp('generated_at')->nullable()->change();
        });
    }
};
