<?php

namespace App\Jobs;

use App\Models\ChapterExport;
use App\Services\AudioProbe;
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
 * Exportação de vídeo do capítulo (Salvar Vídeo do editor): codifica o
 * vídeo original com o codec/contêiner/qualidade configurados em
 * Configurações → Multimídia e troca a trilha de áudio pelo mix da timeline
 * (codec de áudio configurado). O progresso (percentual + fps convertidos)
 * vem do `-progress` do ffmpeg e alimenta a tela de progresso pelo polling
 * do status do ChapterExport.
 */
class ExportChapterVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 7200;

    public function __construct(
        public ChapterExport $export,
    ) {}

    public function handle(): void
    {
        $chapter = $this->export->chapter;

        if ($chapter->original_video_path === '') {
            $this->failExport('O capítulo não tem vídeo original.');

            return;
        }

        $videoAbs = Storage::disk('public')->path($chapter->original_video_path);
        if (! is_file($videoAbs)) {
            $this->failExport('Arquivo de vídeo original não encontrado.');

            return;
        }

        $settings = MediaCodecs::forUser($this->export->user);
        $ext = MediaCodecs::videoExtension($settings['video_container']);
        $sampleRate = (int) $settings['audio_sample_rate'];

        // Trecho exportado (seleção inicial/final da timeline): recorta o
        // vídeo no input (-ss) e limita a duração total no output (-t)
        $range = $this->export->meta['range'] ?? null;
        $rangeStart = isset($range['start']) && is_numeric($range['start']) ? max(0.0, (float) $range['start']) : null;
        $rangeEnd = isset($range['end']) && is_numeric($range['end']) ? (float) $range['end'] : null;
        $rangeDuration = $rangeStart !== null && $rangeEnd !== null && $rangeEnd > $rangeStart
            ? $rangeEnd - $rangeStart
            : null;

        // Mix da timeline como trilha (vídeo = input 0, mídias a partir de 1);
        // com trecho, os delays dos clips ficam relativos ao início do trecho
        $mix = ChapterAudioMix::build($chapter, 1, $sampleRate, $rangeStart, $rangeEnd);

        $tmpDir = storage_path('app/tmp/video-'.$this->export->id.'-'.uniqid('', true));
        if (! mkdir($tmpDir, 0777, true) && ! is_dir($tmpDir)) {
            $this->failExport('Falha ao criar diretório temporário.');

            return;
        }

        try {
            $tmpOut = $tmpDir.'/video.'.$ext;
            $totalFrames = $this->probeTotalFrames($videoAbs, $rangeDuration);

            // Filtro via arquivo: com muitos clips o filter_complex inline
            // estoura o limite de linha de comando do Windows (cmd.exe)
            $filterFile = $tmpDir.'/filter.txt';
            file_put_contents($filterFile, $mix['filter_complex']);

            $ffmpeg = (string) config('fishdub.ffmpeg', 'ffmpeg');
            $command = array_merge(
                // Trecho: -ss no input do vídeo (seek rápido e preciso em
                // re-encode); as mídias entram inteiras — os atrim/adelay do
                // mix já ficam relativos ao início do trecho
                $rangeStart !== null
                    ? [$ffmpeg, '-y', '-ss', (string) $rangeStart, '-i', $videoAbs]
                    : [$ffmpeg, '-y', '-i', $videoAbs],
                $mix ? array_merge(...array_map(fn ($in) => ['-i', $in], $mix['inputs'])) : [],
                $mix
                    ? [...FfmpegFilterScript::args($filterFile), '-map', '0:v:0', '-map', '[a]']
                    // sem faixa utilizável: mantém o áudio original do vídeo
                    : ['-map', '0:v:0', '-map', '0:a:0?'],
                MediaCodecs::videoEncoderArgs($settings['video_codec'], $settings['video_quality']),
                MediaCodecs::audioEncoderArgs(
                    $settings['audio_codec'],
                    $settings['video_container'],
                    $settings['audio_bitrate'],
                    $settings['audio_sample_rate'],
                    $settings['audio_bit_depth'],
                ),
                $settings['video_container'] === 'mp4' ? ['-movflags', '+faststart'] : [],
                // Duração total do output = tamanho do trecho (corta vídeo E áudio)
                $rangeDuration !== null ? ['-t', (string) $rangeDuration] : [],
                ['-progress', 'pipe:1', '-nostats', '-loglevel', 'error', $tmpOut],
            );

            $this->export->update([
                'meta' => ['stage' => 'encoding', 'total_frames' => $totalFrames],
            ]);

            $export = $this->export;
            $lastUpdate = 0;
            $stderr = '';
            $process = new Process($command);
            // Os `movie` do filtro usam caminhos relativos ao disco public
            if ($mix !== null) {
                $process->setWorkingDirectory($mix['cwd']);
            }
            $process->setTimeout($this->timeout);
            $process->run(function (string $type, string $buffer) use ($export, $totalFrames, &$lastUpdate, &$stderr): void {
                if ($type === Process::ERR) {
                    // com callback o getErrorOutput() volta vazio: acumula aqui
                    $stderr .= $buffer;

                    return;
                }

                if ($totalFrames <= 0 || ! preg_match('/frame=(\d+)/', $buffer, $frameMatch)) {
                    return;
                }

                // -progress reporta blocos key=value; fps atual da conversão
                preg_match('/fps=([\d.]+)/', $buffer, $fpsMatch);
                $frame = (int) $frameMatch[1];
                $fps = isset($fpsMatch[1]) ? round((float) $fpsMatch[1], 1) : null;

                // grava no máximo 1x/s: a UI faz polling de 1s
                if (time() - $lastUpdate < 1) {
                    return;
                }
                $lastUpdate = time();

                $export->update([
                    'progress' => (int) min(100, round($frame / $totalFrames * 100)),
                    'meta' => array_merge($export->meta ?? [], [
                        'stage' => 'encoding',
                        'frame' => $frame,
                        'fps' => $fps,
                        'total_frames' => $totalFrames,
                    ]),
                ]);
            });

            if (! $process->isSuccessful() || ! is_file($tmpOut)) {
                $this->failExport('ffmpeg falhou: '.mb_substr(trim($stderr) !== '' ? $stderr : $process->getErrorOutput(), -500));

                return;
            }

            $relativePath = "projects/{$chapter->project_id}/chapters/{$chapter->id}/exports/"
                .Str::slug($chapter->name).'-video-'.$this->export->id.'.'.$ext;
            Storage::disk('public')->writeStream($relativePath, fopen($tmpOut, 'rb'));

            $this->export->update([
                'status' => 'ready',
                'progress' => 100,
                'meta' => array_merge($this->export->meta ?? [], ['stage' => 'done']),
                'file_path' => $relativePath,
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->failExport($e->getMessage());
        } finally {
            array_map('unlink', glob($tmpDir.'/*') ?: []);
            @rmdir($tmpDir);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->failExport($e->getMessage());
    }

    /** Total de quadros do vídeo (fps × duração) para o percentual. */
    private function probeTotalFrames(string $videoAbs, ?float $rangeDuration = null): int
    {
        $duration = $rangeDuration ?? app(AudioProbe::class)->duration($videoAbs);
        if ($duration <= 0) {
            return 0;
        }

        $process = new Process([
            (string) config('fishdub.ffprobe', 'ffprobe'), '-v', 'error',
            '-select_streams', 'v:0',
            '-show_entries', 'stream=r_frame_rate',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $videoAbs,
        ]);
        $process->setTimeout(30);
        $process->run();

        $raw = trim($process->getOutput());
        if (preg_match('#^(\d+)/(\d+)$#', $raw, $m) && (int) $m[2] > 0) {
            return (int) ceil(((int) $m[1] / (int) $m[2]) * $duration);
        }
        if (is_numeric($raw) && (float) $raw > 0) {
            return (int) ceil(((float) $raw) * $duration);
        }

        return 0;
    }

    private function failExport(string $error): void
    {
        $this->export->update([
            'status' => 'failed',
            'error' => mb_substr($error, 0, 2000),
            'meta' => array_merge($this->export->meta ?? [], ['stage' => 'failed']),
            'completed_at' => now(),
        ]);
    }
}
