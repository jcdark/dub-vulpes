<?php

namespace App\Jobs;

use App\Models\Song;
use App\Models\SongGeneration;
use App\Services\AudioProbe;
use App\Services\EngineResidency;
use App\Services\LocalModelManager;
use App\Services\Music\VocalExtraction;
use App\Services\Sts\StsManager;
use App\Services\VoiceSimilarity;
use App\Support\SongGpuLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * "Voz do sistema canta" (S7 do módulo de músicas — VOZES.md Caminho C):
 * o STEM VOCAL extraído pelo Demucs é convertido para o timbre de uma voz
 * clonada do app pelo STS existente (Seed-VC/Chatterbox) e mixado de volta
 * com o instrumental (ffmpeg amix com volumes ajustáveis — REGRAS §4, SEM
 * loudnorm). NADA muda no pipeline de dublagem: reusa StsManager/StsParams
 * e a calibração por voz; o resultado entra na MESMA coluna de resultados.
 */
class SingSongWithSystemVoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public SongGeneration $generation,
    ) {
        $this->generation = $generation->withoutRelations();
    }

    public function handle(): void
    {
        /** @var SongGeneration|null $generation */
        $generation = SongGeneration::query()->find($this->generation->id);
        if ($generation === null) {
            return;
        }

        /** @var Song|null $song */
        $song = Song::query()->find($generation->song_id);
        if ($song === null) {
            $generation->update(['status' => 'failed', 'error' => 'A canção não existe mais.']);

            return;
        }

        $lock = SongGpuLock::acquire('voz do sistema canta');

        try {
            $params = $generation->params ?? [];
            $engine = (string) $params['sts_engine'];

            // 1. Stems: extrai ANTES quando a canção ainda não os tem (mesma
            //    trava de GPU da extração da S1)
            if ($song->extract_status !== 'ready') {
                $this->patch($generation, ['stage' => 'extracting']);
                app(VocalExtraction::class)->extract($song);
                $song->refresh();
            }

            if (! $song->vocal_audio_path || ! $song->instrumental_audio_path) {
                throw new \RuntimeException('A canção não tem stems de vocal/instrumental para cantar com a voz do sistema.');
            }

            // 2. Ejeção + carga do STS escolhido (Seed-VC tem sidecar próprio:
            //    ejetar os demais e carregar — mesma sequência do Voice Lab)
            if ((string) config("engines.sts.{$engine}.runtime", '') === 'seedvc') {
                $this->patch($generation, ['status' => 'loading', 'stage' => 'load']);
                app(EngineResidency::class)->enforceSingle('sts', $engine);

                $seedvc = app(LocalModelManager::class, [
                    'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
                ]);
                $seedvc->load('seed_vc', 'sts');
                if (! $seedvc->waitReady('seed_vc', 900)) {
                    $error = $seedvc->status()['seed_vc']['error'] ?? null;
                    throw new \RuntimeException($error ?? 'Timeout ao carregar o modelo Seed-VC.');
                }
            }

            $this->patch($generation, ['stage' => 'sts']);

            $vocalAbsolute = Storage::disk('public')->path($song->vocal_audio_path);
            $referencePath = (string) $params['reference_path'];

            $convertedWav = app(StsManager::class)->engine($engine)->convert(
                $vocalAbsolute,
                null,
                $referencePath,
                $params['knobs'] ?? [],
            );

            try {
                // 3. Mix com o instrumental (volumes ajustáveis, sem loudnorm
                //    — REGRAS §4) e mp3 320k na coluna de resultados
                $this->patch($generation, ['stage' => 'mixing']);

                $audioPath = "projects/{$song->project_id}/songs/{$song->id}/geracoes/{$generation->id}.mp3";
                $mixed = $this->mix(
                    $convertedWav,
                    Storage::disk('public')->path($song->instrumental_audio_path),
                    (float) ($params['vocal_volume'] ?? 1.0),
                    (float) ($params['instrumental_volume'] ?? 1.0),
                    Storage::disk('public')->path($audioPath),
                );
                if (! $mixed) {
                    throw new \RuntimeException('Falha no mix ffmpeg do vocal convertido com o instrumental.');
                }

                $duration = app(AudioProbe::class)->duration(Storage::disk('public')->path($audioPath));

                // Badge de semelhança (vocal original × cover) — falha NUNCA
                // derruba a geração (mesma filosofia do Voice Lab)
                $similarity = app(VoiceSimilarity::class)->compare($vocalAbsolute, Storage::disk('public')->path($audioPath));

                $generation->update([
                    'status' => 'ready',
                    'stage' => null,
                    'audio_path' => $audioPath,
                    'duration_seconds' => $duration > 0 ? round($duration, 3) : null,
                    'params' => array_merge($generation->params ?? [], [
                        'similarity' => $similarity !== null ? round($similarity, 3) : null,
                    ]),
                    'completed_at' => now(),
                ]);
            } finally {
                @unlink($convertedWav);
                @rmdir(dirname($convertedWav));
            }
        } catch (\Throwable $e) {
            $generation->update([
                'status' => 'failed',
                'stage' => null,
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $e): void
    {
        $generation = SongGeneration::query()->find($this->generation->id);
        if ($generation !== null) {
            $generation->update([
                'status' => 'failed',
                'stage' => null,
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        }
    }

    /** ffmpeg amix: vocal convertido × vocal_volume + instrumental ×
     *  instrumental_volume (mesma duração) → mp3 320k. */
    private function mix(string $vocal, string $instrumental, float $vocalVolume, float $instrumentalVolume, string $target): bool
    {
        @mkdir(dirname($target), 0777, true);

        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y',
            '-i', $vocal,
            '-i', $instrumental,
            '-filter_complex',
            '[0:a]volume='.max(0, $vocalVolume).'[a];'
            .'[1:a]volume='.max(0, $instrumentalVolume).'[b];'
            .'[a][b]amix=inputs=2:duration=longest:dropout_transition=0',
            '-codec:a', 'libmp3lame', '-b:a', '320k',
            $target,
        ]);
        $process->setTimeout(900);
        $process->run();

        return $process->isSuccessful() && is_file($target) && filesize($target) > 0;
    }

    private function patch(SongGeneration $generation, array $values): void
    {
        if ($generation->steps === null) {
            $values['steps'] = [
                ['key' => 'extracting'],
                ['key' => 'load'],
                ['key' => 'sts'],
                ['key' => 'mixing'],
            ];
        }

        $generation->forceFill($values)->save();
    }
}
