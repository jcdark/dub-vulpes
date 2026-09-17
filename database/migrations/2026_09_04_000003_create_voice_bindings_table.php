<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_bindings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voice_id')->constrained()->cascadeOnDelete();
            $table->string('provider')->index();
            $table->string('provider_voice_id')->nullable();
            $table->string('status')->default('ready'); // ready|missing|error
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['voice_id', 'provider']);
        });

        // Seeder: vozes legadas com fish_audio_voice_id ganham binding fish.
        // A coluna legada permanece (remoção futura, após a T3).
        $now = now();
        $rows = DB::table('voices')
            ->whereNotNull('fish_audio_voice_id')
            ->where('fish_audio_voice_id', '!=', '')
            ->get(['id', 'fish_audio_voice_id'])
            ->map(fn ($voice) => [
                'voice_id' => $voice->id,
                'provider' => 'fish',
                'provider_voice_id' => $voice->fish_audio_voice_id,
                'status' => 'ready',
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->all();

        if ($rows !== []) {
            DB::table('voice_bindings')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_bindings');
    }
};
