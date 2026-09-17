<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Models\Voice;
use App\Services\LocalServerSupervisor;
use App\Services\RunnerUnavailableException;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Support\EnginePaths;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Motor TTS local Fish Speech (pesos CC-BY-NC-SA — uso pessoal/aceite NC).
 *
 * O Fish Speech roda como servidor dedicado com API própria (iniciado por
 * `php artisan fish:fishspeech --weights=…`, código instalado em
 * engines/fish-speech com venv própria): o provider só fala HTTP. A clonagem
 * de timbre usa o clipe canônico da voz + o texto desse clipe
 * (example_text) como referência in-context — por isso a voz precisa dos dois.
 */
abstract class FishSpeechLocalProvider implements TtsProvider
{
    /**
     * Presets dos 5 estilos universais para os parâmetros de amostragem do
     * Fish Speech (top_p/temperature/repetition_penalty dos docs oficiais).
     *
     * @var array<string, array{top_p: float, temperature: float, repetition_penalty: float}>
     */
    protected const STYLE_PRESETS = [
        'normal' => ['top_p' => 0.8, 'temperature' => 0.7, 'repetition_penalty' => 1.1],
        'calmo' => ['top_p' => 0.7, 'temperature' => 0.6, 'repetition_penalty' => 1.15],
        'feliz' => ['top_p' => 0.85, 'temperature' => 0.8, 'repetition_penalty' => 1.05],
        'dramatico' => ['top_p' => 0.9, 'temperature' => 0.9, 'repetition_penalty' => 1.0],
        'zangado' => ['top_p' => 0.9, 'temperature' => 0.85, 'repetition_penalty' => 1.0],
    ];

    protected ?User $contextUser = null;

    abstract protected function version(): string;

    abstract public function name(): string;

    /** URL base do servidor desta versão (config fishdub.fishspeech). */
    protected function baseUrl(): string
    {
        return rtrim((string) config("fishdub.fishspeech.{$this->version()}.url"), '/');
    }

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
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

    /**
     * Servidor Fish Speech acessível (GET /v1/health). O modelo vive no
     * processo do servidor — não há estágio de carga via Model Registry.
     */
    public function isConfigured(?User $user): bool
    {
        return $this->healthy();
    }

    public function installed(): bool
    {
        return EnginePaths::fishSpeechInstalled($this->version());
    }

    protected function healthy(): bool
    {
        try {
            return $this->client()->timeout(2)->connectTimeout(1)->get('/v1/health')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function assertVoice(Voice $voice): void
    {
        if (! $voice->reference_audio_path || ! $voice->example_text) {
            throw new VoiceNotBoundException($this->name());
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        $this->assertVoice($voice);

        $reference = Storage::disk('public')->path($voice->reference_audio_path);
        if (! is_file($reference)) {
            throw new VoiceNotBoundException($this->name());
        }

        $preset = self::STYLE_PRESETS[$style] ?? self::STYLE_PRESETS['normal'];

        $payload = [
            'text' => $text,
            'format' => 'mp3',
            'normalize' => true,
            'references' => [
                [
                    'audio' => base64_encode((string) file_get_contents($reference)),
                    'text' => (string) $voice->example_text,
                ],
            ],
            'top_p' => $preset['top_p'],
            'temperature' => $preset['temperature'],
            'repetition_penalty' => $preset['repetition_penalty'],
        ];

        try {
            $response = $this->client()->timeout(900)->post('/v1/tts', $payload);
        } catch (ConnectionException $e) {
            // Servidor fora do ar: tenta subir automaticamente (EXE não tem
            // terminal) e repete uma única vez quando ficar saudável.
            $supervisor = app(LocalServerSupervisor::class);
            $supervisor->ensureFishSpeech($this->version());

            $bootTimeout = (int) config('fishdub.boot_timeout.fishspeech', 600);
            if (! $supervisor->waitFishSpeech($this->version(), $bootTimeout)) {
                throw $this->serverDown($e);
            }

            try {
                $response = $this->client()->timeout(900)->post('/v1/tts', $payload);
            } catch (ConnectionException $e) {
                throw $this->serverDown($e);
            }
        }

        $this->guard($response);

        $audio = (string) $response->body();
        if ($audio === '') {
            throw new RuntimeException('O servidor Fish Speech não devolveu áudio.');
        }

        return $audio;
    }

    /** Motores locais não têm catálogo: as vozes são as canônicas do usuário. */
    public function listVoices(?User $user): array
    {
        return [];
    }

    protected function client(): PendingRequest
    {
        $client = Http::baseUrl($this->baseUrl())->acceptJson();

        $token = config('fishdub.fishspeech.api_key');
        if (is_string($token) && $token !== '') {
            $client->withToken($token);
        }

        return $client;
    }

    protected function guard(Response $response): void
    {
        if ($response->failed()) {
            $detail = $response->body();
            throw new RuntimeException(
                'Fish Speech (V'.$this->version().') respondeu HTTP '.$response->status().': '
                .mb_substr($detail, 0, 500),
            );
        }
    }

    protected function serverDown(ConnectionException $e): RunnerUnavailableException
    {
        return new RunnerUnavailableException(
            'Servidor Fish Speech V'.$this->version()
            .' não ficou disponível — o início automático falhou. Consulte storage/logs/fishspeech-'
            .$this->version().'.log. ('.$e->getMessage().')',
        );
    }
}
