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
}
