<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voices', function (Blueprint $table) {
            // Motor local preferido para gerar com esta voz (config/engines.php
            // tts.* kind=local). Null = padrão do sistema.
            $table->string('local_engine')->nullable()->after('example_text');
        });
    }

    public function down(): void
    {
        Schema::table('voices', function (Blueprint $table) {
            $table->dropColumn('local_engine');
        });
    }
};
