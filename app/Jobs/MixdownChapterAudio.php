<?php

namespace App\Jobs;

use App\Models\ChapterExport;
use App\Services\ChapterAudioMix;
use App\Support\FfmpegFilterScript;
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

        // Opções do diálogo "Salvar áudio" da exportação; sem elas, as
        // preferências de Configurações → Multimídia
        $options = $this->export->meta['audio_export'] ?? null;
        if (is_array($options) && isset($options['codec'], $options['container'])) {
            $codec = (string) $options['codec'];
            $container = (string) $options['container'];
            $ext = (string) ($options['ext'] ?? MediaCodecs::audioExtension($codec));
            $sampleRate = (int) $options['sample_rate'];
            $bitrate = (string) $options['bitrate'];
            $bitDepth = (string) $options['bit_depth'];
        } else {
            $settings = MediaCodecs::forUser($this->export->user);
            $codec = $settings['audio_codec'];
            $container = 'mkv';
            $ext = MediaCodecs::audioExtension($codec);
            $sampleRate = (int) $settings['audio_sample_rate'];
            $bitrate = $settings['audio_bitrate'];
            $bitDepth = $settings['audio_bit_depth'];
        }

        // contêiner só restringe o vídeo: mixdown sai sempre no codec escolhido;
        // com trecho exportado (seleção da timeline), os delays ficam relativos
        // ao início do trecho e a duração total é limitada com -t
        $range = $this->export->meta['range'] ?? null;
        $rangeStart = isset($range['start']) && is_numeric($range['start']) ? max(0.0, (float) $range['start']) : null;
        $rangeEnd = isset($range['end']) && is_numeric($range['end']) ? (float) $range['end'] : null;
        $rangeDuration = $rangeStart !== null && $rangeEnd !== null && $rangeEnd > $rangeStart
            ? $rangeEnd - $rangeStart
            : null;

        $mix = ChapterAudioMix::build($chapter, 0, $sampleRate, $rangeStart, $rangeEnd);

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
                [(string) config('fishdub.ffmpeg', 'ffmpeg'), '-y'],
                array_merge(...array_map(fn ($in) => ['-i', $in], $mix['inputs'])),
                [
                    ...FfmpegFilterScript::args($filterFile), // sintaxe nova/antiga conforme o binário
                    '-map', '[a]',
                ],
                MediaCodecs::audioEncoderArgs(
                    $codec,
                    $container,
                    $bitrate,
                    (string) $sampleRate,
                    $bitDepth,
                ),
                ['-ac', '2'],
                // Trecho: limita a duração do mix (double protection — o
                // atrim final do filter_complex já recorta)
                $rangeDuration !== null ? ['-t', (string) $rangeDuration] : [],
                [$tmpOut],
            );

            // Os `movie` do filtro usam caminhos relativos ao disco public
            (new Process($command))
                ->setWorkingDirectory($mix['cwd'])
                ->setTimeout($this->timeout)
                ->mustRun();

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
