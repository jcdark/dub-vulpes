<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Partitura ABC (S4 do módulo de músicas): status do job de score na
 *  própria canção (mesma máquina de estados da extração de vocal). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->string('score_status', 20)->default('pending')->after('score_source');
            $table->text('score_error')->nullable()->after('score_status');
        });
    }

    public function down(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->dropColumn(['score_status', 'score_error']);
        });
    }
};
