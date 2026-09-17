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
     * @param  int  $indexOffset  deslocamento dos índices de input (export
     *                            de vídeo reserva o 0 para o arquivo de vídeo)
     * @param  int  $sampleRate  taxa de normalização das mídias (aformat)
     * @return array{inputs: array<int, string>, filter_complex: string, total_duration: float}|null
     */
    public static function build(Chapter $chapter, int $indexOffset = 0, int $sampleRate = 44100): ?array
    {
        $tracks = $chapter->tracks()
            ->where('type', 'audio')
            ->where('is_muted', false)
            ->with('clips')
            ->get();

        $clips = $tracks
            ->flatMap(fn ($track) => $track->clips
                ->filter(fn ($clip) => $clip->media_path)
                ->map(fn ($clip) => ['clip' => $clip, 'volume' => (float) $track->volume])
            )
            ->values();

        if ($clips->isEmpty()) {
            return null;
        }

        $totalDuration = (float) $clips->max(fn ($item) => (float) $item['clip']->end_time);

        // Deduplica mídias: cada arquivo único vira um único input
        $mediaIndex = [];
        $inputs = [];
        foreach ($clips as $item) {
            $path = $item['clip']->media_path;
            if (! isset($mediaIndex[$path])) {
                if (! self::isUsableAudio($path)) {
                    continue;
                }
                $mediaIndex[$path] = $indexOffset + count($inputs);
                $inputs[] = Storage::disk('public')->path($path);
            }
        }

        if ($inputs === []) {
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
                if ($usage > 1) {
                    $outs = implode('', array_map(
                        fn ($n) => "[m{$idx}s{$n}]",
                        range(0, $usage - 1),
                    ));
                    $filters[] = "[{$idx}:a]aformat=sample_rates={$sampleRate}:channel_layouts=stereo,asplit={$usage}{$outs}";
                } else {
                    $filters[] = "[{$idx}:a]aformat=sample_rates={$sampleRate}:channel_layouts=stereo[m{$idx}s0]";
                }
            }

            $source = '[m'.$idx.'s'.$splitCounter[$path]++.']';

            $offset = (float) $clip->media_offset;
            $duration = (float) $clip->end_time - (float) $clip->start_time;
            $delayMs = (int) round(((float) $clip->start_time) * 1000);

            $filter = "{$source}atrim=start={$offset}:duration={$duration}"
                .',asetpts=PTS-STARTPTS';

            if ($delayMs > 0) {
                $filter .= ",adelay={$delayMs}:all=1";
            }

            if (abs($item['volume'] - 1.0) > 0.001) {
                $filter .= ',volume='.number_format($item['volume'], 2, '.', '');
            }

            $label = "[c{$k}]";
            $filter .= $label;
            $filters[] = $filter;
            $labels[] = $label;
        }

        if ($labels === []) {
            return null;
        }

        $mixInputs = implode('', $labels);
        $filterComplex = implode(';', $filters)
            .";{$mixInputs}amix=inputs=".count($labels)
            .":duration=longest:normalize=0,atrim=duration={$totalDuration}[a]";

        return [
            'inputs' => $inputs,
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
