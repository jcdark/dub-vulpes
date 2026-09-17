<?php

namespace App\Services\Tts;

/**
 * Fish Speech V1 local — pesos openaudio-s1-mini (~0,5B; ~4 GB de VRAM em
 * fp16, roda em GPUs modestas como a RTX 3060).
 */
class FishSpeechV1LocalProvider extends FishSpeechLocalProvider
{
    protected function version(): string
    {
        return 'v1';
    }

    public function name(): string
    {
        return 'fish_speech_v1';
    }
}
