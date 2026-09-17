<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            ProfileSeeder::class,
            CategorySeeder::class,
            TagSeeder::class,
            // Emoções alimentam o autocomplete "[..." do Gerar Áudio — sem
            // elas o dropdown simplesmente não abre (regressão pós-fresh).
            // Os seeders de idioma completam es/fr/ch de linhas antigas.
            EmotionSeeder::class,
            EmotionLanguageSeeder::class,
            VoiceDescriptorLanguageSeeder::class,
        ]);
    }
}
