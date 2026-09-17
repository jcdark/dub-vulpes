<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clip_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clip_id')->nullable()->constrained('track_clips')->cascadeOnDelete();
            $table->foreignId('track_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind')->default('generate'); // generate|regenerate|convert (T5)
            $table->string('engine');
            $table->foreignId('voice_id')->nullable()->constrained()->nullOnDelete();
            $table->string('style')->nullable();
            $table->string('strategy')->default('tts'); // tts|tts_sts|sts_only (T5)
            $table->text('text')->nullable();
            $table->foreignId('target_track_id')->nullable()->constrained('tracks')->nullOnDelete();
            $table->string('status')->default('processing'); // processing|loading|ready|failed
            $table->text('error')->nullable();
            $table->string('warning')->nullable();
            $table->string('media_path')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clip_generations');
    }
};
