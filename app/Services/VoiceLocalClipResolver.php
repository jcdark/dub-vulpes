<?php

namespace App\Services;

use App\Models\Voice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Garante o CLIPE DE REFERÊNCIA local de uma voz: se `reference_audio_path`
 * não existe (voz clonada no Fish online, importada do ElevenLabs etc.),
 * baixa o áudio disponível — a amostra do modelo Fish ou a prévia do
 * ElevenLabs — e grava como clipe canônico. É o que torna vozes criadas na
 * nuvem compatíveis com os motores locais (Drama-3/Fish Speech) e alimenta
 * o player do modal de edição.
 */
class VoiceLocalClipResolver
{
    /**
     * Caminho relativo do clipe local da voz — baixando-o quando faltar.
     * null quando nenhuma fonte tem áudio.
     */
    public static function ensure(Voice $voice): ?string
    {
        if ($voice->reference_audio_path
            && Storage::disk('public')->exists($voice->reference_audio_path)) {
            return $voice->reference_audio_path;
        }

        $source = self::audioSource($voice);
        if ($source === null) {
            return null;
        }

        $bytes = self::download($source);
        if ($bytes === null || $bytes === '') {
            return null;
        }

        $path = 'voices/'.$voice->id.'/reference-'.uniqid().'.mp3';
        Storage::disk('public')->put($path, $bytes);
        $voice->update(['reference_audio_path' => $path]);

        return $path;
    }

    /** URL da amostra do modelo Fish (samples[0].audio ou task_id). */
    public static function fishSampleUrl(string $fishId): ?string
    {
        try {
            $model = FishAudioApi::make()->getModel($fishId);
        } catch (\Throwable) {
            return null;
        }

        $sample = $model['samples'][0] ?? null;
        $url = $sample['audio'] ?? null;
        if (! $url && ! empty($sample['task_id'])) {
            $url = 'https://platform.r2.fish.audio/task/'.$sample['task_id'].'.mp3';
        }

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Grava o clipe canônico a partir de uma amostra JÁ obtida (modelo do
     * catálogo Fish buscado pelo chamador) — evita um segundo getModel.
     * null quando a amostra não tem áudio utilizável.
     */
    public static function ensureFromSample(Voice $voice, ?array $sample): ?string
    {
        if ($voice->reference_audio_path
            && Storage::disk('public')->exists($voice->reference_audio_path)) {
            return $voice->reference_audio_path;
        }

        $url = $sample['audio'] ?? null;
        if (! $url && ! empty($sample['task_id'])) {
            $url = 'https://platform.r2.fish.audio/task/'.$sample['task_id'].'.mp3';
        }
        if (! is_string($url) || $url === '') {
            return null;
        }

        $bytes = self::download($url);
        if ($bytes === null || $bytes === '') {
            return null;
        }

        $path = 'voices/'.$voice->id.'/reference-'.uniqid().'.mp3';
        Storage::disk('public')->put($path, $bytes);
        $voice->update(['reference_audio_path' => $path]);

        return $path;
    }

    /**
     * Whitelist de hosts de onde o servidor pode baixar áudio de voz:
     * Fish Audio (inclusive o bucket R2 que serve as amostras pré-assinadas),
     * ElevenLabs e o bucket público de prévias no Google Storage.
     */
    public static function allowedHost(string $url): bool
    {
        return (bool) (preg_match('#^https://([a-z0-9-]+\.)*fish\.audio/#i', $url)
            || preg_match('#^https://[a-z0-9-]+\.r2\.cloudflarestorage\.com/fish-platform-data/#i', $url)
            || preg_match('#^https://([a-z0-9-]+\.)*elevenlabs\.io/#i', $url)
            || preg_match('#^https://storage\.googleapis\.com/eleven-public-prod/#i', $url));
    }

    /** Fonte de áudio da voz sem clipe local: amostra Fish ou prévia ElevenLabs. */
    protected static function audioSource(Voice $voice): ?string
    {
        $bindings = $voice->relationLoaded('bindings') ? $voice->bindings : $voice->bindings()->get();

        $fishId = $voice->fish_audio_voice_id
            ?: $bindings->first(fn ($binding) => $binding->provider === 'fish')?->provider_voice_id;
        if ($fishId) {
            $url = self::fishSampleUrl((string) $fishId);
            if ($url !== null) {
                return $url;
            }
        }

        return $bindings
            ->first(fn ($binding) => $binding->provider === 'elevenlabs')
            ?->metadata['preview_url'] ?? null;
    }

    /**
     * Baixa o áudio da fonte: data URI (amostra Fish embutida) ou URL —
     * domínios conhecidos apenas (SSRF guard).
     */
    protected static function download(string $source): ?string
    {
        if (preg_match('#^data:audio/[^;]+;base64,(.+)$#s', $source, $m)) {
            $bytes = base64_decode($m[1], true);

            return ($bytes === false || $bytes === '') ? null : $bytes;
        }

        if (! self::allowedHost($source)) {
            return null;
        }

        try {
            $response = Http::timeout(60)
                ->withOptions(['verify' => (bool) config('fish.verify_ssl', true)])
                ->get($source);
        } catch (\Throwable) {
            return null;
        }

        return $response->successful() ? (string) $response->body() : null;
    }
}
