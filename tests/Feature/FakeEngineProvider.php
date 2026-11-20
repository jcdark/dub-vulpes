<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voice;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Services\Tts\TtsProvider;

/** Fake de TtsProvider compartilhado pelos testes de geração (cloud-like). */
class FakeEngineProvider implements TtsProvider
{
    public int $calls = 0;

    public string $lastStyle = '';

    /** Última prosódia recebida via withProsody (null = não chamado). */
    public ?array $lastProsody = null;

    public ?VoiceNotBoundException $throwBound = null;

    public ?\RuntimeException $failInTts = null;

    public function name(): string
    {
        return 'fish';
    }

    public function styles(): array
    {
        return ['normal' => 'Normal', 'calmo' => 'Calmo'];
    }

    public function isConfigured(?User $user): bool
    {
        return true;
    }

    public function installed(): bool
    {
        return true;
    }

    public function assertVoice(Voice $voice): void
    {
        if ($this->throwBound !== null) {
            throw $this->throwBound;
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        if ($this->throwBound !== null) {
            throw $this->throwBound;
        }
        if ($this->failInTts !== null) {
            throw $this->failInTts;
        }

        $this->calls++;
        $this->lastStyle = $style;

        return 'FAKE-MP3-BYTES';
    }

    public function listVoices(?User $user): array
    {
        return [];
    }

    public function withUser(?User $user): static
    {
        return $this;
    }

    public function withProsody(?array $prosody): static
    {
        $this->lastProsody = $prosody;

        return $this;
    }
}
