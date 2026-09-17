<?php

namespace App\Services\ElevenLabs;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente HTTP da API do ElevenLabs (verificado 04/09/2026):
 * auth via header xi-api-key; TTS POST /v1/text-to-speech/{voice_id};
 * vozes GET /v1/voices; usuário/validação GET /v1/user.
 */
class ElevenLabsClient
{
    public function __construct(
        protected string $apiKey,
        protected string $baseUrl = 'https://api.elevenlabs.io',
        protected ?string $model = null,
    ) {
        $this->baseUrl = rtrim($this->baseUrl, '/');
        $this->model ??= (string) config('engines.tts.elevenlabs.model', 'eleven_multilingual_v2');
    }

    /**
     * Gera áudio e devolve o binário mp3.
     *
     * @param  array{stability: float, similarity_boost: float, style: float}  $voiceSettings
     */
    public function tts(string $voiceId, string $text, array $voiceSettings): string
    {
        $response = $this->client()
            ->timeout(120)
            ->post("/v1/text-to-speech/{$voiceId}", [
                'text' => $text,
                'model_id' => $this->model,
                'voice_settings' => $voiceSettings,
            ]);

        $this->guard($response);

        return $response->body();
    }

    /**
     * @return array<int, array{id: string, name: string, category: ?string, description: ?string, preview_url: ?string, labels: array<string, mixed>}>
     */
    public function voices(): array
    {
        $response = $this->client()->timeout(60)->get('/v1/voices');
        $this->guard($response);

        $voices = array_filter((array) ($response->json('voices') ?? []), 'is_array');

        return array_values(array_map(fn (array $voice): array => [
            'id' => (string) ($voice['voice_id'] ?? ''),
            'name' => (string) ($voice['name'] ?? 'Sem nome'),
            'category' => $voice['category'] ?? null,
            'description' => $voice['description'] ?? null,
            'preview_url' => $voice['preview_url'] ?? null,
            'labels' => (array) ($voice['labels'] ?? []),
        ], $voices));
    }

    /**
     * Voice design (Text to Voice): descreve a voz em texto e recebe prévias
     * geradas (sem criar a voz na conta).
     *
     * @return array<int, array{generated_voice_id: string, audio_base64: string, media_type: ?string, duration_secs: ?float}>
     */
    public function designVoice(string $description, string $text): array
    {
        $response = $this->client()
            ->timeout(120)
            ->post('/v1/text-to-voice/design', [
                'voice_description' => $description,
                'text' => $text,
            ]);

        $this->guard($response);

        $previews = array_filter((array) ($response->json('previews') ?? []), 'is_array');

        return array_values(array_map(fn (array $preview): array => [
            'generated_voice_id' => (string) ($preview['generated_voice_id'] ?? ''),
            'audio_base64' => (string) ($preview['audio_base64'] ?? ''),
            'media_type' => $preview['media_type'] ?? null,
            'duration_secs' => isset($preview['duration_secs']) ? (float) $preview['duration_secs'] : null,
        ], $previews));
    }

    /**
     * Plano e cota da conta (usado para validar a chave).
     *
     * @return array{tier: ?string, character_count: ?int, character_limit: ?int}
     */
    public function user(): array
    {
        $response = $this->client()->timeout(60)->get('/v1/user');
        $this->guard($response);

        $subscription = (array) ($response->json('subscription') ?? []);

        return [
            'tier' => $subscription['tier'] ?? null,
            'character_count' => isset($subscription['character_count']) ? (int) $subscription['character_count'] : null,
            'character_limit' => isset($subscription['character_limit']) ? (int) $subscription['character_limit'] : null,
        ];
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withHeaders(['xi-api-key' => $this->apiKey])
            ->acceptJson();
    }

    /** Mensagem para o erro clássico "copiou o ID da chave, não a chave". */
    public static function keyIdUsedMessage(): string
    {
        return 'Você copiou o ID da chave, não a chave secreta. A chave do ElevenLabs começa com "sk_" '
            .'e só é exibida no diálogo que abre ao criar (ou rotacionar) a chave — gere outra e copie o valor completo ali.';
    }

    protected function guard(Response $response): void
    {
        if ($response->status() === 401) {
            // detail vem como objeto ({status, message, ...}) ou string
            $detail = $response->json('detail');
            $reason = is_array($detail) && is_string($detail['message'] ?? null)
                ? $detail['message']
                : (is_string($detail) && $detail !== '' ? $detail : 'Invalid API key');

            throw new InvalidApiKeyException("Chave rejeitada pelo ElevenLabs: {$reason}");
        }

        // 400 + api_key_id_used_as_api_key: colaram o ID da chave no lugar da
        // chave secreta (começa com sk_) — mensagem amigável em vez do JSON cru
        if ($response->status() === 400) {
            $detail = (array) ($response->json('detail') ?? []);
            if (($detail['status'] ?? null) === 'api_key_id_used_as_api_key'
                || ($detail['code'] ?? null) === 'api_key_id_used_as_api_key'
            ) {
                throw new InvalidApiKeyException(self::keyIdUsedMessage());
            }
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'ElevenLabs API returned HTTP '.$response->status().': '.mb_substr($response->body(), 0, 500),
            );
        }
    }
}
