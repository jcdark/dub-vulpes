<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('track_clips', function (Blueprint $table) {
            // Offset dentro do arquivo de mídia (modelo Vegas: o clip exibe
            // um trecho da mídia começando em media_offset segundos)
            $table->decimal('media_offset', 8, 3)->default(0)->after('media_path');
        });
    }

    public function down(): void
    {
        Schema::table('track_clips', function (Blueprint $table) {
            $table->dropColumn('media_offset');
        });
    }
};
