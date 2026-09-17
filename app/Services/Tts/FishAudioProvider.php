<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Models\Voice;
use App\Services\Engines\EngineCredentials;
use App\Services\FishAudioApi;
use App\Services\FishAudioTts;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Support\SettingKeys;
use Throwable;

/**
 * Adapter do serviço Fish Audio existente — delega sem mover/renomear as
 * classes originais (regressão zero no fluxo atual).
 */
class FishAudioProvider implements CloudTtsProvider
{
    protected ?User $contextUser = null;

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
    }

    public function name(): string
    {
        return 'fish';
    }

    public function styles(): array
    {
        return [
            'normal' => 'Normal',
            'calmo' => 'Calmo',
            'feliz' => 'Feliz',
            'dramatico' => 'Dramático',
            'zangado' => 'Zangado',
        ];
    }

    public function isConfigured(?User $user): bool
    {
        return $this->credentials()->resolve($user ?? $this->contextUser(), 'fish') !== null;
    }

    public function installed(): bool
    {
        return true;
    }

    public function assertVoice(Voice $voice): void
    {
        if ($voice->fish_audio_voice_id === null || $voice->fish_audio_voice_id === '') {
            throw new VoiceNotBoundException('fish');
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        // Fase 1: coluna legada. A partir da T3 consulta o binding
        // provider='fish' com fallback para a coluna.
        $this->assertVoice($voice);

        return FishAudioTts::make($this->apiKey())->tts($text, $voice->fish_audio_voice_id, $style);
    }

    public function listVoices(?User $user): array
    {
        return FishAudioApi::make($this->apiKey())->listModels(['self' => true])['items'] ?? [];
    }

    public function credentialSettingKey(): string
    {
        return SettingKeys::API_KEY_FISH;
    }

    public function globalFallback(): ?string
    {
        // Decisão do dono (10/09/2026): fish não tem fallback global — vale
        // apenas a chave salva na aplicação; a FISH_API_KEY do .env é ignorada.
        return null;
    }

    public function verifyKey(string $apiKey): array
    {
        try {
            (new FishAudioApi(
                $apiKey,
                (string) config('fish.base_url'),
                (bool) config('fish.verify_ssl', true),
                config('fish.ca_bundle'),
            ))->listModels(['page_size' => 1]);

            return ['ok' => true, 'label' => null, 'detail' => 'Chave válida.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'label' => null, 'detail' => 'Não foi possível validar a chave: '.mb_substr($e->getMessage(), 0, 200)];
        }
    }

    protected function apiKey(): ?string
    {
        return $this->credentials()->resolve($this->contextUser(), 'fish');
    }

    protected function contextUser(): ?User
    {
        if ($this->contextUser !== null) {
            return $this->contextUser;
        }

        return auth()->user() instanceof User ? auth()->user() : null;
    }

    protected function credentials(): EngineCredentials
    {
        return app(EngineCredentials::class);
    }
}
