<?php

namespace App\Jobs;

use App\Models\Song;
use App\Models\SongGeneration;
use App\Services\EngineResidency;
use App\Services\Music\YuE2Provider;
use App\Services\Music\YuE2Workflow;
use App\Support\SongGpuLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Partitura ABC da canção (S4 do módulo de músicas): sub-workflow nodes
 * 1/2/3/4 (AudioEncoderLoader + LoadAudio + SheetSage2AudioToABC) sobre o
 * áudio ATIVO — o ABC sai na saída do node 4 do /history. Salva
 * score/partitura.abc e grava score_abc_path + score_source ('sheetsage').
 *
 * A partitura corre no MESMO servidor ComfyUI da geração: entra na trava
 * global do módulo (REGRAS §5) e ejeta os motores de voz residentes.
 */
class GenerateSongScore implements ShouldQueue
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
        /** @var Song|null $song */
        $song = Song::query()->find($this->song->id);
        if ($song === null) {
            return;
        }

        $lock = SongGpuLock::acquire('partitura');

        try {
            $song->update(['score_status' => 'processing', 'score_error' => null]);

            // Ejetar motores de voz residentes (mesma placa do ComfyUI)
            $residency = app(EngineResidency::class);
            $residency->enforceSingle('tts', '__none__');
            $residency->enforceSingle('sts', '__none__');

            $inputFile = $this->stageInputAudio($song);
            $provider = app(YuE2Provider::class);

            try {
                $promptId = $provider->submit(YuE2Workflow::scoreOnly([
                    'audio' => $inputFile,
                    'mode' => 'melody',
                ]));

                $entry = $provider->awaitResult($promptId);

                $abc = $provider->textOutput($entry, '4');
                if ($abc === null || trim($abc) === '') {
                    throw new \RuntimeException(
                        'O SheetSage2 não devolveu partitura ABC na saída do node 4.',
                    );
                }

                $abcPath = "projects/{$song->project_id}/songs/{$song->id}/score/partitura.abc";
                Storage::disk('public')->put($abcPath, $abc);

                $song->update([
                    'score_abc_path' => $abcPath,
                    'score_source' => 'sheetsage',
                    'score_status' => 'ready',
                    'score_error' => null,
                ]);
            } finally {
                @unlink(
                    str_replace('/', DIRECTORY_SEPARATOR, (string) config('fishdub.comfyui.input_dir'))
                    .DIRECTORY_SEPARATOR.$inputFile,
                );
            }
        } catch (\Throwable $e) {
            $song->update(['score_status' => 'failed', 'score_error' => mb_substr($e->getMessage(), 0, 2000)]);
        } finally {
            $lock->release();
        }
    }

    /** Cópia WAV do áudio ATIVO no input dir (apagada no finally). */
    private function stageInputAudio(Song $song): string
    {
        $source = $song->activeAudioPath();

        if (! $source || ! Storage::disk('public')->exists($source)) {
            throw new \RuntimeException('A canção não tem áudio ativo para gerar a partitura.');
        }

        $inputDir = str_replace('/', DIRECTORY_SEPARATOR, (string) config('fishdub.comfyui.input_dir'));
        if (! is_dir($inputDir)) {
            throw new \RuntimeException('O input dir do ComfyUI não existe: '.$inputDir);
        }

        $name = 'fishdub-song-'.$song->id.'-score.wav';
        $target = $inputDir.DIRECTORY_SEPARATOR.$name;

        $ffmpeg = (string) config('fishdub.ffmpeg', 'ffmpeg');
        $process = new Process([$ffmpeg, '-y', '-i', Storage::disk('public')->path($source), '-ar', '44100', '-ac', '2', $target]);
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($target)) {
            throw new \RuntimeException('Falha ao preparar o áudio de entrada da partitura: '
                .mb_substr($process->getErrorOutput(), 0, 500));
        }

        return $name;
    }
}
