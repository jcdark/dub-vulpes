<?php

namespace Tests\Feature;

use App\Models\Emotion;
use Database\Seeders\EmotionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O autocomplete "[..." do Gerar Áudio depende da tabela emotions. Ela é
 * referência (não dado do usuário) e já se perdeu num migrate:fresh porque o
 * EmotionSeeder não estava no DatabaseSeeder — este teste guarda a regressão.
 */
class EmotionSeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_seed_restores_emotions(): void
    {
        $this->seed();

        $this->assertGreaterThan(0, Emotion::count());
        $this->assertDatabaseHas('emotions', [
            'emotion_br' => 'Feliz',
            'emotion_en' => 'happy',
        ]);
    }

    public function test_emotion_seeder_is_idempotent(): void
    {
        $this->seed(EmotionSeeder::class);
        $this->seed(EmotionSeeder::class);

        $this->assertSame(1, Emotion::where('emotion_en', 'happy')->count());
    }
}
