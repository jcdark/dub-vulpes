<?php

namespace App\Jobs;

use App\Models\ChapterExport;
use App\Services\ChapterAudioMix;
use App\Support\MediaCodecs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Mixdown do capítulo (modelo Vegas "mix to new track"): soma TODAS as faixas
 * de áudio não mudas em um único arquivo no codec configurado em
 * Configurações → Multimídia (padrão FLAC 48 kHz 16 bits).
 *
 * Pipeline otimizada em UMA passada FFmpeg (ver ChapterAudioMix): um input
 * por mídia única, mídias repetidas compartilhadas via asplit, cada clip com
 * atrim + adelay + volume, amix final de uma vez.
 */
class MixdownChapterAudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public ChapterExport $export,
    ) {}

    public function handle(): void
    {
        $chapter = $this->export->chapter;

        $settings = MediaCodecs::forUser($this->export->user);
        $sampleRate = (int) $settings['audio_sample_rate'];
        $ext = MediaCodecs::audioExtension($settings['audio_codec']);

        // contêiner só restringe o vídeo: mixdown sai sempre no codec escolhido
        $mix = ChapterAudioMix::build($chapter, 0, $sampleRate);

        if ($mix === null) {
            $this->export->update([
                'status' => 'failed',
                'error' => 'Nenhuma faixa de áudio com mídia para mixar (verifique o mute).',
                'completed_at' => now(),
            ]);

            return;
        }

        $tmpDir = storage_path('app/tmp/mixdown-'.$this->export->id.'-'.uniqid('', true));
        if (! mkdir($tmpDir, 0777, true) && ! is_dir($tmpDir)) {
            $this->fail(new \RuntimeException('Falha ao criar diretório temporário.'));

            return;
        }

        try {
            $tmpOut = $tmpDir.'/mixdown.'.$ext;

            // Filtro via arquivo: com muitos clips o filter_complex inline
            // estoura o limite de linha de comando do Windows (cmd.exe)
            $filterFile = $tmpDir.'/filter.txt';
            file_put_contents($filterFile, $mix['filter_complex']);

            $command = array_merge(
                ['ffmpeg', '-y'],
                array_merge(...array_map(fn ($in) => ['-i', $in], $mix['inputs'])),
                [
                    '-filter_complex_script', $filterFile,
                    '-map', '[a]',
                ],
                MediaCodecs::audioEncoderArgs(
                    $settings['audio_codec'],
                    'mkv',
                    $settings['audio_bitrate'],
                    $settings['audio_sample_rate'],
                    $settings['audio_bit_depth'],
                ),
                ['-ac', '2', $tmpOut],
            );

            (new Process($command))->setTimeout($this->timeout)->mustRun();

            $relativePath = "projects/{$chapter->project_id}/chapters/{$chapter->id}/exports/"
                .Str::slug($chapter->name).'-mixdown-'.$this->export->id.'.'.$ext;
            Storage::disk('public')->writeStream($relativePath, fopen($tmpOut, 'rb'));

            $this->export->update([
                'status' => 'ready',
                'file_path' => $relativePath,
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->export->update([
                'status' => 'failed',
                'error' => $e->getMessage(),
                'completed_at' => now(),
            ]);
        } finally {
            array_map('unlink', glob($tmpDir.'/*') ?: []);
            @rmdir($tmpDir);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->export->update([
            'status' => 'failed',
            'error' => $e->getMessage(),
            'completed_at' => now(),
        ]);
    }
}
