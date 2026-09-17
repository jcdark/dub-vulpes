<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A coluna original_audio_path (FLAC extraído no upload do vídeo) existia no
 * banco de dev sem migration correspondente — esta migration formaliza o
 * schema (idempotente: pula se a coluna já existir, como no PostgreSQL dev).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('chapters', 'original_audio_path')) {
            Schema::table('chapters', function (Blueprint $table) {
                $table->string('original_audio_path')->nullable()->after('original_video_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('chapters', 'original_audio_path')) {
            Schema::table('chapters', function (Blueprint $table) {
                $table->dropColumn('original_audio_path');
            });
        }
    }
};
