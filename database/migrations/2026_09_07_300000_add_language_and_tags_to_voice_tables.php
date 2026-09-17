<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idioma (com região, ex.: pt-BR/pt-PT) e tags nas vozes locais — mesmos
 * campos do modelo do Fish Audio — e idioma nas vozes de referência.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voices', function (Blueprint $table) {
            $table->string('language', 10)->nullable()->after('local_engine');
            $table->json('tags')->nullable()->after('language');
        });

        Schema::table('reference_voices', function (Blueprint $table) {
            $table->string('language', 10)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('voices', function (Blueprint $table) {
            $table->dropColumn(['language', 'tags']);
        });

        Schema::table('reference_voices', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
