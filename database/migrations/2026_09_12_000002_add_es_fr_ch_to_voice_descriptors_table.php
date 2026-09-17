<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Descrições de voz nos novos idiomas da interface (es/fr/ch): nomes
 * exibidos no dropdown do autocomplete de "Descreva como você quer a voz".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_descriptors', function (Blueprint $table) {
            $table->string('name_es')->default('')->after('name_en');
            $table->string('name_fr')->default('')->after('name_es');
            $table->string('name_ch')->default('')->after('name_fr');
        });
    }

    public function down(): void
    {
        Schema::table('voice_descriptors', function (Blueprint $table) {
            $table->dropColumn(['name_es', 'name_fr', 'name_ch']);
        });
    }
};
