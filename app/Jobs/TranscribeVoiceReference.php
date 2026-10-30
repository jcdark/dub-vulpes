<?php

namespace App\Jobs;

use App\Models\Voice;
use App\Services\VoiceReferenceTranscriber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Transcreve o clipe de referência de uma voz e grava o texto em
 * example_text — botão "Transcrever áudio" do modal de edição (e base do
 * preenchimento automático antes de gerar com Drama-3/Fish Speech).
 *
 * Status para o polling da UI: chave em cache (queue database) —
 * {status: queued|running|done|failed, error?}. Sem chave: example_text
 * preenchido = done; caso contrário idle.
 */
class TranscribeVoiceReference implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public static function statusKey(int $voiceId): string
    {
        return 'voice-ref-transcribe.'.$voiceId;
    }

    public function __construct(
        public Voice $voice,
    ) {}

    public function handle(): void
    {
        $key = self::statusKey($this->voice->id);
        Cache::store('database')->put($key, ['status' => 'running'], now()->addMinutes(15));

        try {
            $text = VoiceReferenceTranscriber::transcribe($this->voice);

            $this->voice->update(['example_text' => $text]);

            Cache::store('database')->put($key, ['status' => 'done'], now()->addMinutes(15));
        } catch (Throwable $e) {
            Cache::store('database')->put($key, [
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 500),
            ], now()->addMinutes(15));
        }
    }

    public function failed(Throwable $e): void
    {
        Cache::store('database')->put(self::statusKey($this->voice->id), [
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 500),
        ], now()->addMinutes(15));
    }
}
