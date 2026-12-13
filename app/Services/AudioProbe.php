<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * Duração de arquivos de áudio via ffprobe (0.0 quando o arquivo não existe
 * ou o ffprobe falha — nunca lança).
 */
class AudioProbe
{
    public function duration(string $absolutePath): float
    {
        if (! is_file($absolutePath)) {
            return 0.0;
        }

        $process = new Process([
            config('fishdub.ffprobe', 'ffprobe'),
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $absolutePath,
        ]);
        $process->setTimeout(60);
        $process->run();

        return $process->isSuccessful() ? (float) trim($process->getOutput()) : 0.0;
    }

    /**
     * Pico de volume do arquivo via ffmpeg volumedetect (dB, negativo).
     * null quando o arquivo não existe, não é decodificável ou o ffmpeg
     * falha — nunca lança; quem chama decide o que fazer sem a medida.
     */
    public function maxVolume(string $absolutePath): ?float
    {
        if (! is_file($absolutePath)) {
            return null;
        }

        $process = new Process([
            config('fishdub.ffmpeg', 'ffmpeg'),
            '-hide_banner',
            '-i', $absolutePath,
            '-af', 'volumedetect',
            '-f', 'null', '-',
        ]);
        $process->setTimeout(120);
        $process->run();

        if (preg_match('/max_volume:\s*(-[\d.]+|-inf)\s*dB/', $process->getErrorOutput(), $m)) {
            // silêncio digital absoluto o ffmpeg reporta -inf
            return str_contains($m[1], 'inf') ? -999.0 : (float) $m[1];
        }

        return null;
    }
}
