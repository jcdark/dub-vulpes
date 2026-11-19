<?php

namespace App\Services\Music;

use App\Models\Song;
use App\Support\GpuPolicy;
use App\Support\HfToken;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Extração de vocal/instrumental da canção (Demucs htdemucs two-stems via o
 * modo novo `--separate-vocals` do audio-split.py — GUIA §8 do módulo).
 *
 * Compartilhado pelo job ExtractSongVocals (S1) e pelo SingSongWithSystemVoice
 * (S7, que extrai os stems quando a canção ainda não os tem). Placa escolhida
 * PELO SCRIPT (pick_device da policy — principal → apoio; REGRAS §5): sem
 * CUDA_VISIBLE_DEVICES fixo. As saídas são renomeadas para vocal.wav /
 * instrumental.wav no storage da canção (REGRAS §4).
 */
class VocalExtraction
{
    /** Máquina de estados da extração na própria canção. */
    public function extract(Song $song, ?callable $stage = null): void
    {
        $sourcePath = $song->original_audio_path;
        if (! $sourcePath || ! Storage::disk('public')->exists($sourcePath)) {
            throw new \RuntimeException('A canção não tem áudio original para extrair o vocal.');
        }

        $song->update([
            'extract_status' => 'processing',
            'extract_error' => null,
        ]);

        $stage?->('extracting');

        // Diretório de trabalho: o modo --separate-vocals grava os stems em
        // <out>/separate_vocals/htdemucs/<base>/ (temp apagado no finally)
        $workDir = storage_path('app/tmp/song-extract-'.$song->id.'-'.uniqid('', true));
        if (! @mkdir($workDir, 0777, true) && ! is_dir($workDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário de extração.');
        }

        try {
            $ext = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) ?: 'mp3';
            $input = $workDir.DIRECTORY_SEPARATOR.'input.'.$ext;
            copy(Storage::disk('public')->path($sourcePath), $input);

            $ffmpegDir = dirname((string) config('fishdub.ffmpeg', 'ffmpeg'));

            $process = new Process(
                [
                    (string) config('fishdub.python', 'python'),
                    resource_path('python').DIRECTORY_SEPARATOR.'audio-split.py',
                    '--separate-vocals', 'input.'.$ext,
                    '--device', 'auto',
                ],
                $workDir,
                array_filter([
                    'FISHDUB_GPU_POLICY' => GpuPolicy::path(),
                    'FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json'),
                    'FISHDUB_HF_TOKEN' => HfToken::resolve(),
                    'FISHDUB_FFMPEG_DIR' => is_dir($ffmpegDir) ? $ffmpegDir : null,
                ]),
            );
            $process->setTimeout(1800);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new \RuntimeException(
                    'Falha na separação de vocal (Demucs): '
                    .mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 1000),
                );
            }

            $stemsBase = $workDir.DIRECTORY_SEPARATOR.'separate_vocals'.DIRECTORY_SEPARATOR
                .'htdemucs'.DIRECTORY_SEPARATOR.'input';
            $vocals = $stemsBase.DIRECTORY_SEPARATOR.'vocals.wav';
            $instrumental = $stemsBase.DIRECTORY_SEPARATOR.'no_vocals.wav';

            foreach (['vocal' => $vocals, 'instrumental' => $instrumental] as $stem => $absolute) {
                if (! is_file($absolute)) {
                    throw new \RuntimeException("O stem {$stem} não foi gerado pelo Demucs.");
                }

                $relative = "projects/{$song->project_id}/songs/{$song->id}/stems/{$stem}.wav";
                Storage::disk('public')->writeStream($relative, fopen($absolute, 'rb'));
            }

            $song->update([
                'vocal_audio_path' => "projects/{$song->project_id}/songs/{$song->id}/stems/vocal.wav",
                'instrumental_audio_path' => "projects/{$song->project_id}/songs/{$song->id}/stems/instrumental.wav",
                'extract_status' => 'ready',
                'extract_error' => null,
                'extracted_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $song->update([
                'extract_status' => 'failed',
                'extract_error' => mb_substr($e->getMessage(), 0, 2000),
            ]);

            throw $e;
        } finally {
            $this->cleanup($workDir);
        }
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
