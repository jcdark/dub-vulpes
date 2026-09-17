<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chapter_transcriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('processing'); // processing|ready|failed
            $table->text('error')->nullable();
            $table->string('language')->default('pt');
            $table->string('model');
            $table->string('device')->nullable();
            $table->string('json_path')->nullable();
            $table->string('srt_path')->nullable();
            $table->unsignedInteger('segments_count')->nullable();
            $table->decimal('duration_seconds', 10, 3)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['chapter_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chapter_transcriptions');
    }
};
