<?php

namespace App\Services\Tts;

/**
 * Fish Speech V2 local — pesos s2-pro (4B; recomendação oficial ≥24 GB de
 * VRAM). Registrado para máquinas equipadas; em GPUs menores o servidor não
 * sobe e a engine aparece como offline.
 */
class FishSpeechV2LocalProvider extends FishSpeechLocalProvider
{
    protected function version(): string
    {
        return 'v2';
    }

    public function name(): string
    {
        return 'fish_speech_v2';
    }
}
