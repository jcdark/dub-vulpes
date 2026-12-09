<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Models\Voice;
use App\Services\AudioPitch;
use App\Services\Engines\EngineCredentials;
use App\Services\FishAudioApi;
use App\Services\FishAudioTts;
use App\Services\SettingsRepository;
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

    /** Modelo escolhido na geração (modal do editor) — vence o setting. */
    protected ?string $overrideModel = null;

    /**
     * Prosódia da geração (modal do editor, 19/11/2026): ['speed' => float,
     * 'pitch' => float semitons]. null = velocidade/tom padrão (1 / 0).
     */
    protected ?array $prosody = null;

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
    }

    /** Prosódia (velocidade/tom) desta geração — só o Fish expõe no modal. */
    public function withProsody(?array $prosody): static
    {
        $this->prosody = $prosody;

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

        $audio = FishAudioTts::make($this->apiKey(), $this->model())->tts(
            $text,
            $voice->fish_audio_voice_id,
            $style,
            isset($this->prosody['speed']) ? (float) $this->prosody['speed'] : null,
        );

        // Tom (pitch shift) não existe na API do Fish: aplica pós-geração
        // com ffmpeg. Falha nunca derruba a geração (AudioPitch decide)
        $pitch = isset($this->prosody['pitch']) ? (float) $this->prosody['pitch'] : 0.0;
        if (abs($pitch) >= 0.5 && $audio !== '') {
            @mkdir(storage_path('app/tmp'), 0777, true);
            $tmp = storage_path('app/tmp/prosody-'.uniqid('', true).'.mp3');
            file_put_contents($tmp, $audio);

            if (app(AudioPitch::class)->shift($tmp, $pitch)) {
                $audio = (string) file_get_contents($tmp);
            }

            @unlink($tmp);
        }

        return $audio;
    }

    public function listVoices(?User $user): array
    {
        return FishAudioApi::make($this->apiKey(), $this->model())->listModels(['self' => true])['items'] ?? [];
    }

    /**
     * Modelo de geração Fish Audio desta geração (radios "Modelo de
     * Geração" do modal do editor) com prioridade sobre o setting.
     */
    public function withModel(?string $model): static
    {
        $this->overrideModel = $model;

        return $this;
    }

    /**
     * Modelo de geração Fish Audio do usuário (Configurações → Engines): o
     * valor vai EXATAMENTE no header "model" da API. null = fallback do
     * config (que já resolve o setting quando há auth de web; aqui cobre os
     * jobs, onde o contexto vem de withUser()).
     */
    protected function model(): ?string
    {
        if ($this->overrideModel !== null) {
            return $this->overrideModel;
        }

        $user = $this->contextUser();

        // normalizeModel: setting salva com um modelo aposentado (ex.: o
        // s2.1-pro-free que a Fish tirou do ar) volta para o default em vez
        // de vazar um ID morto no header "model"
        return $user !== null
            ? FishAudioApi::normalizeModel(app(SettingsRepository::class)->get($user, SettingKeys::FISH_MODEL))
            : null;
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
