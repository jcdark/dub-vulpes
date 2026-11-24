<?php

namespace App\Services;

use App\Models\Chapter;
use Illuminate\Support\Facades\Storage;

/**
 * Pipeline do mix das faixas de áudio não mudas do capítulo (modelo Vegas
 * "mix to new track"): um input por mídia única, mídias repetidas por vários
 * clips compartilhadas via asplit, cada clip com janela da mídia
 * (media_offset + duração) posicionada na timeline (adelay) e volume da
 * faixa. Usada pelo mixdown (Salvar Áudio) e pela exportação de vídeo
 * (Salvar Vídeo — vídeo como input 0 e mídias deslocadas pelo indexOffset).
 */
class ChapterAudioMix
{
    private const VIDEO_EXTENSIONS = ['mkv', 'mp4', 'avi', 'mov', 'webm', 'wmv', 'm4v'];

    /**
     * As mídias entram pelo filtro `movie` DENTRO do filter_complex_script:
     * cada clip de áudio virava um `-i` na linha de comando e com capítulos
     * grandes (150+ arquivos de caminhos longos) estourava o limite de
     * 32 KB do CreateProcess no Windows ("O nome do arquivo ou a extensão é
     * muito grande" — bug do 21/11/2026). O arquivo de filtro não tem limite;
     * os caminhos são RELATIVOS ao disco public e os consumidores precisam
     * rodar o ffmpeg com cwd = `cwd` retornado.
     *
     * @param  int  $indexOffset  deslocamento dos índices de input (export
     *                            de vídeo reserva o 0 para o arquivo de vídeo)
     * @param  int  $sampleRate  taxa de normalização das mídias (aformat)
     * @param  float|null  $rangeStart  início do trecho exportado (seleção da
     *                                  timeline) — delays/atrims relativos a ele
     * @param  float|null  $rangeEnd  fim do trecho exportado
     * @return array{inputs: array<int, string>, cwd: string, filter_complex: string, total_duration: float}|null
     */
    public static function build(
        Chapter $chapter,
        int $indexOffset = 0,
        int $sampleRate = 44100,
        ?float $rangeStart = null,
        ?float $rangeEnd = null,
    ): ?array {
        $rangeStart = $rangeStart !== null ? max(0.0, $rangeStart) : null;
        $rangeEnd = $rangeEnd !== null && $rangeEnd > ($rangeStart ?? 0) ? $rangeEnd : null;

        $tracks = $chapter->tracks()
            ->where('type', 'audio')
            ->where('is_muted', false)
            ->with('clips')
            ->get();

        $clips = $tracks
            ->flatMap(fn ($track) => $track->clips
                ->filter(fn ($clip) => $clip->media_path)
                // Trecho exportado: só clips que intersectam o range
                ->filter(fn ($clip) => $rangeStart === null
                    || ((float) $clip->end_time > $rangeStart && (float) $clip->start_time < $rangeEnd))
                ->map(fn ($clip) => ['clip' => $clip, 'volume' => (float) $track->volume])
            )
            ->values();

        if ($clips->isEmpty()) {
            return null;
        }

        if ($rangeStart !== null) {
            $totalDuration = ($rangeEnd ?? (float) $clips->max(fn ($item) => (float) $item['clip']->end_time)) - $rangeStart;
        } else {
            $totalDuration = (float) $clips->max(fn ($item) => (float) $item['clip']->end_time);
        }

        // Deduplica mídias: cada arquivo único vira um único source `movie`
        // no filtro (o caminho relativo é resolvido pelo cwd do processo)
        $mediaIndex = [];
        foreach ($clips as $item) {
            $path = $item['clip']->media_path;
            if (! isset($mediaIndex[$path]) && self::isUsableAudio($path)) {
                $mediaIndex[$path] = $indexOffset + count($mediaIndex);
            }
        }

        if ($mediaIndex === []) {
            return null;
        }

        // Conta quantos clips usam cada mídia (asplit quando > 1)
        $usagePerMedia = [];
        foreach ($clips as $item) {
            $path = $item['clip']->media_path;
            if (isset($mediaIndex[$path])) {
                $usagePerMedia[$path] = ($usagePerMedia[$path] ?? 0) + 1;
            }
        }

        // Monta o filter_complex em uma passada:
        // fase 1 (por mídia): [i:a]aformat + asplit (se alimenta N clips)
        // fase 2 (por clip):  [s]atrim(media_offset, dur) + adelay + volume
        $filters = [];
        $labels = [];
        $splitCounter = [];

        foreach ($clips as $k => $item) {
            $clip = $item['clip'];
            $path = $clip->media_path;
            $idx = $mediaIndex[$path] ?? null;
            if ($idx === null) {
                continue;
            }

            $usage = $usagePerMedia[$path];

            if (! isset($splitCounter[$path])) {
                $splitCounter[$path] = 0;
                // Caminho relativo ao disco public, barra sempre normal —
                // sem `:` (drive) nem `\` (escape do filter graph)
                $relPath = str_replace('\\', '/', $path);
                if ($usage > 1) {
                    $outs = implode('', array_map(
                        fn ($n) => "[m{$idx}s{$n}]",
                        range(0, $usage - 1),
                    ));
                    $filters[] = "movie=filename={$relPath}:streams=a[m{$idx}base];"
                        ."[m{$idx}base]aformat=sample_rates={$sampleRate}:channel_layouts=stereo,asplit={$usage}{$outs}";
                } else {
                    $filters[] = "movie=filename={$relPath}:streams=a[m{$idx}base];"
                        ."[m{$idx}base]aformat=sample_rates={$sampleRate}:channel_layouts=stereo[m{$idx}s0]";
                }
            }

            $source = '[m'.$idx.'s'.$splitCounter[$path]++.']';

            $offset = (float) $clip->media_offset;
            $duration = (float) $clip->end_time - (float) $clip->start_time;
            $delayMs = (int) round(((float) $clip->start_time) * 1000);

            // Trecho exportado: a janela da mídia é recortada ao que cai
            // dentro do range e o delay vira relativo ao início do trecho
            if ($rangeStart !== null) {
                $visibleStart = max((float) $clip->start_time, $rangeStart);
                $visibleEnd = min((float) $clip->end_time, $rangeEnd);
                if ($visibleEnd <= $visibleStart) {
                    continue;
                }
                $offset += $visibleStart - (float) $clip->start_time;
                $duration = $visibleEnd - $visibleStart;
                $delayMs = (int) round(($visibleStart - $rangeStart) * 1000);
            }

            $filter = "{$source}atrim=start={$offset}:duration={$duration}"
                .',asetpts=PTS-STARTPTS';

            if ($delayMs > 0) {
                $filter .= ",adelay={$delayMs}:all=1";
            }

            if (abs($item['volume'] - 1.0) > 0.001) {
                $filter .= ',volume='.number_format($item['volume'], 2, '.', '');
            }

            // apad: preenche cada clip com silêncio até a duração total da
            // timeline. O `atrim=duration=` DEPOIS do amix=duration=longest
            // truncava o mix no delay do 1º clip (bug do ffmpeg desta build —
            // o mixdown do cap 85 saía com 3s de silêncio, 24/11/2026). Com
            // todos os clips do mesmo tamanho, o amix entrega a duração certa
            $filter .= ',apad=whole_dur='.number_format($totalDuration, 3, '.', '');

            $label = "[c{$k}]";
            $filter .= $label;
            $filters[] = $filter;
            $labels[] = $label;
        }

        if ($labels === []) {
            return null;
        }

        $mixInputs = implode('', $labels);
        // Sem atrim final: os clips já vêm preenchidos até totalDuration pelo
        // apad, então o amix (duration=longest) entrega exatamente essa duração
        $filterComplex = implode(';', $filters)
            .";{$mixInputs}amix=inputs=".count($labels)
            .':duration=longest:normalize=0[a]';

        return [
            'inputs' => [], // mídias agora vivem nos `movie` do filtro (sem limite de linha)
            'cwd' => Storage::disk('public')->path('/'),
            'filter_complex' => $filterComplex,
            'total_duration' => $totalDuration,
        ];
    }

    private static function isUsableAudio(string $relativePath): bool
    {
        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if (in_array($ext, self::VIDEO_EXTENSIONS, true)) {
            return false;
        }

        return file_exists(Storage::disk('public')->path($relativePath));
    }
}
