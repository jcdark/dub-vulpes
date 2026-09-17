<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voices', function (Blueprint $table) {
            $table->string('reference_audio_path')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('voices', function (Blueprint $table) {
            $table->string('reference_audio_path')->nullable(false)->change();
        });
    }
};
