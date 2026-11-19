<?php

namespace App\Jobs;

use App\Models\Song;
use App\Services\Music\VocalExtraction;
use App\Support\SongGpuLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Extração de vocal/instrumental da canção (S1 do módulo de músicas): roda o
 * Demucs two-stems pelo modo novo do audio-split.py e renomeia as saídas para
 * stems/vocal.wav + stems/instrumental.wav no storage da canção. Máquina de
 * estados na própria canção (pending → processing → ready|failed) e trava
 * anti-paralelismo com geração/STS (REGRAS §5 do módulo).
 */
class ExtractSongVocals implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public Song $song,
    ) {
        $this->song = $song->withoutRelations();
    }

    public function handle(): void
    {
        // Canção apagada enquanto o job esperava a fila: nada a fazer
        if (! Song::query()->find($this->song->id)) {
            return;
        }

        $lock = SongGpuLock::acquire('extração de vocal');

        try {
            app(VocalExtraction::class)->extract($this->song->refresh());
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->song->refresh()->update([
            'extract_status' => 'failed',
            'extract_error' => mb_substr($e->getMessage(), 0, 2000),
        ]);
    }
}
