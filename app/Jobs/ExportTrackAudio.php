<?php

namespace App\Jobs;

use App\Models\TrackExport;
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
 * Renderiza uma faixa de áudio em um único arquivo (lacunas com silêncio),
 * no codec configurado em Configurações → Multimídia (padrão FLAC 48 kHz).
 * Roda em background via queue worker; o frontend consulta o status do
 * TrackExport e baixa o arquivo quando status = ready.
 */
class ExportTrackAudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public TrackExport $export,
    ) {}

    public function handle(): void
    {
        $track = $this->export->track;
        $clips = $track->clips()->orderBy('start_time')->get();

        if ($clips->isEmpty()) {
            $this->export->update([
                'status' => 'failed',
                'error' => 'Nenhum clip de áudio para exportar.',
                'completed_at' => now(),
            ]);

            return;
        }

        // Trecho exportado (seleção inicial/final da timeline): recorta só
        // essa parte — os delays ficam relativos ao início do trecho e a
        // duração total (silêncio base) é o tamanho do trecho
        $range = $this->export->options['range'] ?? null;
        $rangeStart = isset($range['start']) && is_numeric($range['start']) ? max(0.0, (float) $range['start']) : null;
        $rangeEnd = isset($range['end']) && is_numeric($range['end']) ? (float) $range['end'] : null;
        $hasRange = $rangeStart !== null && $rangeEnd !== null && $rangeEnd > $rangeStart;

        if ($hasRange) {
            // só clips que intersectam o trecho selecionado
            $clips = $clips->filter(
                fn ($c) => (float) $c->end_time > $rangeStart && (float) $c->start_time < $rangeEnd
            )->values();

            if ($clips->isEmpty()) {
                $this->export->update([
                    'status' => 'failed',
                    'error' => 'Nenhum clip de áudio no trecho selecionado.',
                    'completed_at' => now(),
                ]);

                return;
            }
        }

        $totalDuration = $hasRange ? $rangeEnd - $rangeStart : (float) $clips->max('end_time');
        $tmpDir = storage_path('app/tmp/export-'.$this->export->id.'-'.uniqid('', true));
        if (! mkdir($tmpDir, 0777, true) && ! is_dir($tmpDir)) {
            $this->fail(new \RuntimeException('Falha ao criar diretório temporário.'));

            return;
        }

        try {
            $parts = [$this->renderSilence($tmpDir, $totalDuration)];

            foreach ($clips as $i => $clip) {
                $start = (float) $clip->start_time;
                $end = (float) $clip->end_time;
                // Janela visível do clip dentro do trecho (modelo Vegas): a
                // mídia toca em media_offset + (playhead - start_time)
                $visibleStart = $hasRange ? max($start, $rangeStart) : $start;
                $visibleEnd = $hasRange ? min($end, $rangeEnd) : $end;
                $mediaStart = (float) $clip->media_offset + ($visibleStart - $start);
                $duration = $visibleEnd - $visibleStart;
                // delay relativo ao início do trecho (não ao zero da faixa)
                $delay = $visibleStart - ($hasRange ? $rangeStart : 0.0);

                $part = $this->renderClip($tmpDir, $i, $clip, $mediaStart, $duration);
                if ($part === null) {
                    continue;
                }
                $parts[] = $this->mixOver($tmpDir, $i, end($parts), $part, $delay);
            }

            // Codec final: opções do diálogo "Salvar áudio" da exportação
            // (formato/codec/kHz/kbps/bits); sem elas, as preferências de
            // Configurações → Multimídia (os intermediários são FLAC sem
            // perdas; só o arquivo final converte)
            $options = $this->export->options;
            if (is_array($options) && isset($options['codec'], $options['container'])) {
                $codec = (string) $options['codec'];
                $container = (string) $options['container'];
                $ext = (string) ($options['ext'] ?? MediaCodecs::audioExtension($codec));
                $bitrate = (string) $options['bitrate'];
                $sampleRate = (string) $options['sample_rate'];
                $bitDepth = (string) $options['bit_depth'];
            } else {
                $settings = MediaCodecs::forUser($this->export->user);
                $codec = $settings['audio_codec'];
                $container = 'mkv';
                $ext = MediaCodecs::audioExtension($codec);
                $bitrate = $settings['audio_bitrate'];
                $sampleRate = $settings['audio_sample_rate'];
                $bitDepth = $settings['audio_bit_depth'];
            }

            $final = $tmpDir.'/final.'.$ext;
            $this->runFfmpeg(array_merge(
                [(string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', end($parts)],
                MediaCodecs::audioEncoderArgs($codec, $container, $bitrate, $sampleRate, $bitDepth),
                // duração exata da base (silêncio): com trecho, é o tamanho
                // do trecho — garante que o arquivo final não passe disso
                ['-t', (string) $totalDuration, '-ac', '2', $final],
            ));

            // Move o resultado final para o disco público
            $relativePath = "projects/{$track->chapter->project_id}/chapters/{$track->chapter_id}/exports/"
                .Str::slug($track->name).'-'.$this->export->id.'.'.$ext;
            Storage::disk('public')->writeStream(
                $relativePath,
                fopen($final, 'rb'),
            );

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

    private function runFfmpeg(array $command): void
    {
        (new Process($command))->setTimeout($this->timeout)->mustRun();
    }

    private function renderSilence(string $tmpDir, float $duration): string
    {
        $silence = $tmpDir.'/silence.flac';
        $this->runFfmpeg([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y',
            '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo',
            '-t', (string) $duration,
            '-c:a', 'flac', $silence,
        ]);

        return $silence;
    }

    private function renderClip(string $tmpDir, int $i, $clip, float $mediaStart, float $duration): ?string
    {
        if (! $clip->media_path) {
            return null;
        }

        // Nunca processa arquivos de vídeo — apenas áudio pertence à faixa
        $ext = strtolower(pathinfo($clip->media_path, PATHINFO_EXTENSION));
        if (in_array($ext, ['mkv', 'mp4', 'avi', 'mov', 'webm', 'wmv', 'm4v'], true)) {
            return null;
        }

        $src = Storage::disk('public')->path($clip->media_path);
        if (! file_exists($src)) {
            return null;
        }

        $part = "{$tmpDir}/part-{$i}.flac";
        $this->runFfmpeg([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y',
            // trecho da mídia que o clip exibe (modelo Vegas) — já recortado
            // pela janela visível quando há trecho selecionado
            '-ss', (string) $mediaStart,
            '-i', $src,
            '-map', '0:a:0',
            '-t', (string) $duration,
            '-ar', '44100', '-ac', '2',
            '-c:a', 'flac', $part,
        ]);

        return $part;
    }

    private function mixOver(string $tmpDir, int $i, string $base, string $part, float $startTime): string
    {
        $mixed = "{$tmpDir}/mixed-{$i}.flac";
        $delayMs = (int) round($startTime * 1000);
        $this->runFfmpeg([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y',
            '-i', $base, '-i', $part,
            '-filter_complex',
            "[1:a]adelay={$delayMs}|{$delayMs}[d];[0:a][d]amix=inputs=2:duration=first:normalize=0[a]",
            '-map', '[a]', '-c:a', 'flac', $mixed,
        ]);

        return $mixed;
    }
}
