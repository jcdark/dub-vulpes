<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('reference_audio_path');
            $table->string('fish_audio_voice_id')->nullable();
            $table->text('example_text')->nullable();
            $table->text('audio_example_text')->nullable();
            $table->string('avatar')->nullable();
            $table->timestamps();
        });

        Schema::create('category_voice', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('voice_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_voice');
        Schema::dropIfExists('voices');
    }
};
