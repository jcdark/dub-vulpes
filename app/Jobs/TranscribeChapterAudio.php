<?php

namespace App\Jobs;

use App\Models\ChapterTranscription;
use App\Support\GpuPolicy;
use App\Support\HfToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Transcreve o áudio original do capítulo com WhisperX
 * (`audio-split.py --transcribe`) e grava o JSON/SRT no projeto.
 * Template do padrão SplitClipStems (status machine + workdir + cleanup).
 */
class TranscribeChapterAudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public function __construct(
        public ChapterTranscription $transcription,
    ) {}

    public function handle(): void
    {
        $transcription = $this->transcription;
        $chapter = $transcription->chapter;

        if (! $chapter->original_audio_path) {
            $this->fail(new \RuntimeException('O capítulo não possui áudio original.'));

            return;
        }

        $source = Storage::disk('public')->path($chapter->original_audio_path);
        if (! file_exists($source)) {
            $this->fail(new \RuntimeException('Arquivo de áudio do capítulo não encontrado.'));

            return;
        }

        $workDir = storage_path('app/tmp/transcribe-'.$transcription->id.'-'.uniqid('', true));
        if (! mkdir($workDir, 0777, true) && ! is_dir($workDir)) {
            $this->fail(new \RuntimeException('Falha ao criar diretório temporário.'));

            return;
        }

        copy($source, $workDir.DIRECTORY_SEPARATOR.'input.flac');

        try {
            $scriptDir = realpath(resource_path('python'));
            $process = new Process(
                [
                    config('fishdub.python'),
                    $scriptDir.DIRECTORY_SEPARATOR.'audio-split.py',
                    '--transcribe', 'input.flac',
                    '--model', $transcription->model,
                    '--language', $transcription->language,
                    '--device', 'auto',
                    '--out', 'transcription.json',
                ],
                $workDir,
                [
                    'FISHDUB_HF_TOKEN' => HfToken::resolve(),
                    'FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json'),
                    'FISHDUB_GPU_POLICY' => GpuPolicy::path(),
                    'FISHDUB_MODELS_DIR' => config('fishdub.models_dir'),
                    // whisperx (load_audio) usa o binário ffmpeg, que pode não
                    // estar no PATH herdado (o Apache/fcgid só repassa o do
                    // sistema) — o script injeta a pasta no PATH antes de usar
                    'FISHDUB_FFMPEG_DIR' => self::ffmpegDir(),
                ],
            );
            $process->setTimeout($this->timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new \RuntimeException('Falha na transcrição: '.mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 2000));
            }

            $jsonFile = $workDir.DIRECTORY_SEPARATOR.'transcription.json';
            $srtFile = $workDir.DIRECTORY_SEPARATOR.'transcription.srt';
            if (! is_file($jsonFile)) {
                throw new \RuntimeException('O script não gerou o transcription.json.');
            }

            $payload = json_decode((string) file_get_contents($jsonFile), true) ?: [];
            $segments = $payload['segments'] ?? [];
            if (count($segments) < 1) {
                throw new \RuntimeException('A transcrição não retornou segmentos.');
            }

            $folder = "projects/{$chapter->project_id}/chapters/{$chapter->id}/transcriptions";
            $base = "transcription-{$transcription->id}";

            Storage::disk('public')->put("{$folder}/{$base}.json", (string) file_get_contents($jsonFile));
            if (is_file($srtFile)) {
                Storage::disk('public')->put("{$folder}/{$base}.srt", (string) file_get_contents($srtFile));
            }

            $transcription->update([
                'status' => 'ready',
                'device' => $payload['device'] ?? null,
                'segments_count' => count($segments),
                'duration_seconds' => $payload['duration'] ?? null,
                'json_path' => "{$folder}/{$base}.json",
                'srt_path' => is_file($srtFile) ? "{$folder}/{$base}.srt" : null,
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $transcription->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'completed_at' => now(),
            ]);
        } finally {
            $this->cleanup($workDir);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->transcription->update([
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 2000),
            'completed_at' => now(),
        ]);
    }

    /**
     * Pasta do ffmpeg para o PATH do processo filho: o config traz o caminho
     * completo do binário (no CLI o PATH do usuário resolve, mas o filho do
     * HTTP herda só o PATH do sistema, sem a pasta do ffmpeg).
     */
    private static function ffmpegDir(): string
    {
        $dir = dirname((string) config('fishdub.ffmpeg', 'ffmpeg'));

        return $dir !== '.' && is_dir($dir) ? $dir : '';
    }

    private function cleanup(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
