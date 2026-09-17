<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('track_clip_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('track_clip_id')->constrained('track_clips')->cascadeOnDelete();
            $table->text('content')->nullable();
            $table->string('media_path')->nullable();
            $table->foreignId('voice_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('generated_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('track_clip_histories');
    }
};
