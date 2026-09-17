<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emoções nos novos idiomas da interface (es/fr/ch): nomes exibidos no
 * dropdown do autocomplete "[" e inseridos como tag em inglês (emotion_en).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emotions', function (Blueprint $table) {
            $table->string('emotion_es')->default('')->after('emotion_en');
            $table->string('emotion_fr')->default('')->after('emotion_es');
            $table->string('emotion_ch')->default('')->after('emotion_fr');
        });
    }

    public function down(): void
    {
        Schema::table('emotions', function (Blueprint $table) {
            $table->dropColumn(['emotion_es', 'emotion_fr', 'emotion_ch']);
        });
    }
};
