<?php

namespace App\Services;

class FishAudioTts extends FishAudioApi
{
    /**
     * Presets de estilo de fala: ajustam os parâmetros de geração do TTS.
     *
     * @var array<string, array{temperature: float, top_p: float, normalize: bool, repetition_penalty: float}>
     */
    public const STYLES = [
        'normal' => [
            'temperature' => 0.7,
            'top_p' => 0.7,
            'normalize' => true,
            'repetition_penalty' => 1.2,
        ],
        'calmo' => [
            'temperature' => 0.3,
            'top_p' => 0.5,
            'normalize' => true,
            'repetition_penalty' => 1.1,
        ],
        'feliz' => [
            'temperature' => 0.8,
            'top_p' => 0.80,
            'normalize' => false,
            'repetition_penalty' => 1.15,
        ],
        'dramatico' => [
            'temperature' => 1.0,
            'top_p' => 0.90,
            'normalize' => false,
            'repetition_penalty' => 1.05,
        ],
        'zangado' => [
            'temperature' => 0.95,
            'top_p' => 0.85,
            'normalize' => false,
            'repetition_penalty' => 1.05,
        ],
    ];

    /**
     * Gera áudio (TTS) no Fish Audio. Retorna o binário do áudio.
     *
     * @param  string  $text  Texto a ser falado
     * @param  string  $referenceId  ID da voz no Fish Audio
     * @param  string  $style  Preset de estilo (normal, calmo, feliz, dramatico, zangado)
     * @param  float|null  $speed  Velocidade da fala (0.5–2.0; null/1 = normal).
     *                             O tom não existe no prosody da API — fica no
     *                             pós-processamento (AudioPitch)
     */
    public function tts(string $text, string $referenceId, string $style = 'normal', ?float $speed = null): string
    {
        $preset = self::STYLES[$style] ?? self::STYLES['normal'];

        return $this->requestBinary('POST', '/v1/tts', [
            'text' => $text,
            'reference_id' => $referenceId,
            'temperature' => $preset['temperature'],
            'top_p' => $preset['top_p'],
            'chunk_length' => 300,
            'normalize' => $preset['normalize'],
            'format' => 'mp3',
            'mp3_bitrate' => 128,
            'latency' => 'normal',
            'max_new_tokens' => 1024,
            'prosody' => [
                'speed' => $speed ?? 1,
                'volume' => 0,
                'normalize_loudness' => true,
            ],
            'repetition_penalty' => $preset['repetition_penalty'],
        ]);
    }

    /**
     * Requisição que retorna binário (áudio) em vez de JSON.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function requestBinary(string $method, string $path, array $payload): string
    {
        $headers = [
            'Authorization: Bearer '.$this->apiKey,
            'Content-Type: application/json',
            $this->modelHeader(),
        ];

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $this->baseUrl.$path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => $headers,
        ] + $this->sslOptions());

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($err) {
            throw new \RuntimeException('Fish Audio API error: '.$err);
        }
        if ($status >= 400) {
            throw new \RuntimeException("Fish Audio API returned HTTP {$status}: {$response}");
        }

        return $response === false ? '' : $response;
    }
}
