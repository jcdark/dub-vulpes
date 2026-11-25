<?php

namespace App\Jobs;

use App\Models\ClipGeneration;
use App\Models\TrackClip;
use App\Services\AudioLoudness;
use App\Services\AudioProbe;
use App\Services\ClipHistory;
use App\Services\LocalModelManager;
use App\Services\Sts\StsManager;
use App\Services\Sts\StsParams;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Conversão manual de timbre por clip ("Converter com STS"): substitui o
 * media_path pelo áudio convertido, mantém o start_time e aplica a voz.
 * SEM fallback: erro do STS vira status failed (o áudio original permanece).
 */
class ConvertClipVoiceSts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public ClipGeneration $generation,
    ) {}

    public function handle(): void
    {
        $generation = $this->generation;

        try {
            $voice = $generation->voice; // null quando a referência é da track

            $clip = $generation->clip_id ? TrackClip::find($generation->clip_id) : null;
            if (! $clip || ! $clip->media_path) {
                throw new \RuntimeException('Clip sem áudio para converter.');
            }

            // Timbre-alvo: voz de referência da track (se vinculada) ou o
            // clipe canônico da voz
            $trackReference = $clip->track?->referenceVoice;
            $stsReference = $trackReference; // modelo p/ calibração STS da voz
            $stsReferencePath = null;

            if ($trackReference && is_file($trackReference->absoluteAudioPath())) {
                $stsReferencePath = $trackReference->absoluteAudioPath();
            } elseif ($voice?->reference_audio_path) {
                $candidate = Storage::disk('public')->path($voice->reference_audio_path);
                $stsReferencePath = is_file($candidate) ? $candidate : null;
            }

            if ($stsReferencePath === null) {
                throw new \RuntimeException('STS exige uma voz com clipe de referência local.');
            }

            $generation->update(['status' => 'processing']);

            // Motor STS do usuário (ChatterboxVC × Seed-VC V2)
            $stsName = app(StsManager::class)->defaultEngine($generation->user);
            $stsConfig = (array) config("engines.sts.{$stsName}", []);

            if (($stsConfig['runtime'] ?? null) === 'seedvc') {
                $generation->update(['status' => 'loading']);

                $seedvc = app(LocalModelManager::class, [
                    'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
                ]);
                $seedvc->load('seed_vc', 'sts');
                if (! $seedvc->waitReady('seed_vc', 900)) {
                    $error = $seedvc->status()['seed_vc']['error'] ?? null;
                    throw new \RuntimeException($error ?? 'Timeout ao carregar o modelo Seed-VC.');
                }

                $generation->update(['status' => 'processing']);
            }

            $sts = app(StsManager::class)->engine($stsName, $generation->user);
            $convertedWav = $sts->convert(
                Storage::disk('public')->path($clip->media_path),
                $voice,
                $stsReferencePath,
                // Calibração atrelada à voz de referência (fallback: config)
                app(StsParams::class)->effective($stsReference, $stsName),
            );

            try {
                $folder = dirname($clip->media_path);
                $mp3Path = $folder.'/sts-'.$clip->id.'-'.uniqid().'.mp3';
                // Loudness + mp3 numa ÚNICA geração lossy
                if (! app(AudioLoudness::class)->normalizeAndEncode($convertedWav, Storage::disk('public')->path($mp3Path))) {
                    $this->wavToMp3($convertedWav, Storage::disk('public')->path($mp3Path));
                }

                $duration = app(AudioProbe::class)->duration(Storage::disk('public')->path($mp3Path));

                ClipHistory::archive($clip); // áudio anterior → histórico

                $clip->update([
                    'media_path' => $mp3Path,
                    'media_offset' => 0,
                    'voice_id' => $generation->voice_id,
                    'end_time' => $duration > 0 ? (float) $clip->start_time + $duration : $clip->end_time,
                ]);

                $generation->update([
                    'status' => 'ready',
                    'media_path' => $mp3Path,
                    'completed_at' => now(),
                ]);
            } finally {
                @unlink($convertedWav);
                @rmdir(dirname($convertedWav));
            }
        } catch (\Throwable $e) {
            $generation->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'completed_at' => now(),
            ]);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->generation->update([
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 2000),
            'completed_at' => now(),
        ]);
    }

    private function wavToMp3(string $wavPath, string $mp3Path): void
    {
        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', $wavPath,
            '-codec:a', 'libmp3lame', '-b:a', '128k',
            $mp3Path,
        ]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($mp3Path)) {
            throw new \RuntimeException('Falha ao converter wav para mp3: '.mb_substr($process->getErrorOutput(), 0, 500));
        }
    }
}
