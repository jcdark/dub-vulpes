<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Deslocamento de tom (pitch shift) em semitons via ffmpeg. O tom não existe
 * na API do Fish Audio (o prosody só tem speed/volume), então é aplicado
 * aqui, pós-geração: asetrate com fator 2^(st/12) sobe/abaixa o tom e o
 * atempo compensa para a duração ficar inalterada.
 *
 * Falha NUNCA derruba a geração: o arquivo fica como veio do motor e o
 * motivo vai para o log (mesma filosofia do AudioLoudness).
 */
class AudioPitch
{
    /** Limite do controle do modal (±12 st) — dentro do range do atempo. */
    public const MAX_SEMITONES = 12.0;

    public function shift(string $absolutePath, float $semitones): bool
    {
        if (! is_file($absolutePath) || abs($semitones) < 0.5) {
            return false;
        }

        try {
            $rate = $this->sampleRate($absolutePath);
            $factor = 2 ** ($semitones / 12);

            @mkdir(storage_path('app/tmp'), 0777, true);
            $tmp = storage_path('app/tmp/pitch-'.uniqid('', true).'.mp3');

            $process = new Process([
                (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', $absolutePath,
                '-af', sprintf(
                    'asetrate=%d*%.6f,aresample=%d,atempo=%.6f',
                    $rate, $factor, $rate, 1 / $factor,
                ),
                '-codec:a', 'libmp3lame', '-b:a', '128k',
                $tmp,
            ]);
            $process->setTimeout(300);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($tmp)) {
                throw new RuntimeException('ffmpeg pitch falhou: '.mb_substr($process->getErrorOutput(), -300));
            }

            // Windows: rename sobre arquivo existente não é garantido
            @unlink($absolutePath);
            if (! rename($tmp, $absolutePath)) {
                throw new RuntimeException('Não consegui substituir o arquivo com o tom ajustado.');
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('AudioPitch: tom não aplicado — '.$e->getMessage());

            return false;
        }
    }

    /** Sample rate de entrada (ffprobe) — sem ele o asetrate distorce. */
    private function sampleRate(string $path): int
    {
        $process = new Process([
            (string) config('fishdub.ffprobe', 'ffprobe'),
            '-v', 'error', '-select_streams', 'a:0',
            '-show_entries', 'stream=sample_rate', '-of', 'csv=p=0', $path,
        ]);
        $process->setTimeout(60);
        $process->run();

        $rate = (int) trim($process->getOutput());
        if ($rate <= 0) {
            throw new RuntimeException('ffprobe não retornou o sample rate.');
        }

        return $rate;
    }
}
