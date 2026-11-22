<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * O build recente do ffmpeg REMOVEU a opção `-filter_complex_script`
 * ("Unrecognized option ... Option not found" no git-2026-07-12): a sintaxe
 * nova é `-/filter_complex arquivo` (carrega o VALOR da opção de um arquivo,
 * disponível no ffmpeg ≥ 7.0). Este helper detecta UMA vez por binário
 * (probe curto com silêncio de 0,05s, cacheado para sempre) e devolve os
 * argumentos corretos — builds antigos continuam funcionando.
 */
class FfmpegFilterScript
{
    /** Argumentos que carregam o filter_complex de um arquivo. */
    public static function args(string $filterFile): array
    {
        $binary = (string) config('fishdub.ffmpeg', 'ffmpeg');
        $mtime = is_file($binary) ? (string) filemtime($binary) : '';
        $key = 'fishdub.ffmpeg.filter_script.'.md5($binary.'|'.$mtime);

        $newSyntax = Cache::rememberForever($key, static fn (): bool => self::probe($binary));

        return $newSyntax
            ? ['-/filter_complex', $filterFile]
            : ['-filter_complex_script', $filterFile];
    }

    /** true = o binário aceita a sintaxe nova `-/filter_complex`. */
    private static function probe(string $binary): bool
    {
        $dir = storage_path('app/tmp');
        @mkdir($dir, 0777, true);
        $filter = $dir.'/filter-probe-'.uniqid('', true).'.txt';
        file_put_contents($filter, '[0:a]anull[out]');

        try {
            $process = new Process([
                $binary, '-hide_banner', '-loglevel', 'error',
                '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo',
                '-/filter_complex', $filter,
                '-map', '[out]', '-t', '0.05',
                '-f', 'null', '-',
            ]);
            $process->setTimeout(30);
            $process->run();

            return $process->isSuccessful();
        } catch (\Throwable) {
            return false;
        } finally {
            @unlink($filter);
        }
    }
}
