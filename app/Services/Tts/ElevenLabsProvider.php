<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Models\Voice;
use App\Services\ElevenLabs\ElevenLabsClient;
use App\Services\ElevenLabs\InvalidApiKeyException;
use App\Services\Engines\EngineCredentials;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Support\SettingKeys;
use Illuminate\Support\Facades\Log;
use Throwable;

class ElevenLabsProvider implements CloudTtsProvider
{
    /**
     * Mapa dos 5 estilos universais para voice_settings do ElevenLabs
     * (valores iniciais; manter os ids para UX uniforme entre engines).
     *
     * @var array<string, array{stability: float, similarity_boost: float, style: float}>
     */
    protected const STYLE_MAP = [
        'normal' => ['stability' => 0.5, 'similarity_boost' => 0.75, 'style' => 0.0],
        'calmo' => ['stability' => 0.65, 'similarity_boost' => 0.75, 'style' => 0.0],
        'feliz' => ['stability' => 0.4, 'similarity_boost' => 0.75, 'style' => 0.35],
        'dramatico' => ['stability' => 0.3, 'similarity_boost' => 0.7, 'style' => 0.55],
        'zangado' => ['stability' => 0.35, 'similarity_boost' => 0.7, 'style' => 0.5],
    ];

    protected ?User $contextUser = null;

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
    }

    public function name(): string
    {
        return 'elevenlabs';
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
        return $this->credentials()->resolve($user ?? $this->contextUser(), 'elevenlabs') !== null;
    }

    public function installed(): bool
    {
        return true;
    }

    public function assertVoice(Voice $voice): void
    {
        $binding = $voice->binding('elevenlabs');
        if ($binding === null || $binding->provider_voice_id === null || $binding->provider_voice_id === '') {
            throw new VoiceNotBoundException('elevenlabs');
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        $binding = $voice->binding('elevenlabs');
        $this->assertVoice($voice);

        return $this->client()
            ->tts($binding->provider_voice_id, $text, self::STYLE_MAP[$style] ?? self::STYLE_MAP['normal']);
    }

    public function listVoices(?User $user): array
    {
        return $this->client()->voices();
    }

    public function credentialSettingKey(): string
    {
        return SettingKeys::API_KEY_ELEVENLABS;
    }

    public function globalFallback(): ?string
    {
        return config('engines.globals.elevenlabs');
    }

    public function verifyKey(string $apiKey): array
    {
        // Toda chave real do ElevenLabs começa com sk_ — sem isso não vale a
        // chamada: é o ID da chave colado por engano (erro comum do site)
        if (! str_starts_with($apiKey, 'sk_')) {
            return ['ok' => false, 'label' => null, 'detail' => ElevenLabsClient::keyIdUsedMessage()];
        }

        try {
            $user = (new ElevenLabsClient($apiKey))->user();

            $detail = isset($user['character_count'], $user['character_limit'])
                ? "cota {$user['character_count']}/{$user['character_limit']}"
                : null;

            return ['ok' => true, 'label' => $user['tier'], 'detail' => $detail];
        } catch (InvalidApiKeyException $e) {
            // Motivo exato da API (ex.: "Invalid API key") + como conferir
            Log::warning('Chave ElevenLabs rejeitada na validação', ['reason' => $e->getMessage()]);

            $detail = $e->getMessage();
            if (! str_contains($detail, 'sk_')) {
                $detail = rtrim($detail, '.')
                    .'. Confira se copiou a chave completa (começa com sk_) e se foi criada em elevenlabs.io → Profile + API Keys.';
            }

            return ['ok' => false, 'label' => null, 'detail' => $detail];
        } catch (Throwable $e) {
            return ['ok' => false, 'label' => null, 'detail' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    protected function client(): ElevenLabsClient
    {
        return new ElevenLabsClient((string) $this->credentials()->resolve($this->contextUser(), 'elevenlabs'));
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
