<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->string('avatar')->nullable()->after('voice_id');
        });

        Schema::table('track_clips', function (Blueprint $table) {
            $table->foreignId('voice_id')->nullable()->after('media_path')->constrained('voices')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('track_clips', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voice_id');
        });

        Schema::table('tracks', function (Blueprint $table) {
            $table->dropColumn('avatar');
        });
    }
};
