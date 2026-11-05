<?php

namespace App\Services;

use RuntimeException;

/**
 * Parser de legendas .srt e .ass/.ssa.
 * Converte ambos para blocos simples: [start, end, texto puro].
 */
class SubtitleParser
{
    /**
     * @return array<int, array{start: float, end: float, text: string}>
     */
    public static function parse(string $content, string $extension): array
    {
        // BOM no início gruda na 1ª linha e quebra o casamento do índice/
        // timecode ("\ufeff1" não é numérico) — o 1º bloco era descartado.
        // SRTs de Windows costumam vir com BOM UTF-8; UTF-16 também acontece.
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        } elseif (str_starts_with($content, "\xFF\xFE")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($content, "\xFE\xFF")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
        }

        return match (strtolower($extension)) {
            'srt' => self::parseSrt($content),
            'ass', 'ssa' => self::parseAss($content),
            default => throw new RuntimeException("Formato de legenda não suportado: {$extension}"),
        };
    }

    /**
     * @return array<int, array{start: float, end: float, text: string}>
     */
    public static function parseSrt(string $content): array
    {
        $blocks = [];
        // Normaliza quebras de linha
        $content = str_replace(["\r\n", "\r"], "\n", trim($content));
        $parts = preg_split('/\n\s*\n/', $content);

        foreach ($parts as $part) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $part)), fn ($l) => $l !== ''));
            if (count($lines) < 2) {
                continue;
            }

            // Remove a linha de índice numérico, se houver
            if (preg_match('/^\d+$/', $lines[0])) {
                array_shift($lines);
            }

            if (! preg_match('/(\d{2}:\d{2}:\d{2}[,.]\d{1,3})\s*-->\s*(\d{2}:\d{2}:\d{2}[,.]\d{1,3})/', $lines[0], $m)) {
                continue;
            }

            $blocks[] = [
                'start' => self::timeToSeconds($m[1]),
                'end' => self::timeToSeconds($m[2]),
                'text' => implode("\n", array_slice($lines, 1)),
            ];
        }

        return $blocks;
    }

    /**
     * Parse de .ass/.ssa (formato Advanced SubStation Alpha).
     * Remove TODA a formatação: blocos de override {\...}, tags de estilo,
     * cores, posicionamento e desenho (drawing), extraindo apenas texto puro
     * e tempos — equivalendo ao resultado de um .srt.
     *
     * @return array<int, array{start: float, end: float, text: string}>
     */
    public static function parseAss(string $content): array
    {
        $blocks = [];
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        $lines = explode("\n", $content);
        $formatFields = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if (str_starts_with($line, 'Format:')) {
                // Formato dos campos do evento (Dialogue)
                $fields = array_map('trim', explode(',', substr($line, 7)));
                if (! empty($fields) && in_array('Text', $fields, true)) {
                    $formatFields = $fields;
                }

                continue;
            }

            if (! str_starts_with($line, 'Dialogue:')) {
                continue; // ignora Comment, Style, Fonts, etc.
            }

            $values = array_map('trim', explode(',', substr($line, 9), count($formatFields)));
            if (count($values) < count($formatFields)) {
                continue;
            }

            $event = array_combine($formatFields, $values);
            if (isset($event['Marked']) && str_contains($event['Marked'], '0')) {
                continue; // SSA: legendas não marcadas
            }
            if (isset($event['Layer']) && str_starts_with($event['Layer'], '-1')) {
                continue;
            }

            $text = self::cleanAssText($event['Text'] ?? '');

            // Ignora blocos que ficaram vazios (ex: só drawing commands)
            if (trim($text) === '') {
                continue;
            }

            $blocks[] = [
                'start' => self::assTimeToSeconds($event['Start'] ?? '0:00:00.00'),
                'end' => self::assTimeToSeconds($event['End'] ?? '0:00:00.00'),
                'text' => $text,
            ];
        }

        return $blocks;
    }

    /**
     * Limpa o texto de um Dialogue .ass/.ssa:
     * - remove blocos de override {\pos(...)} {\c&HFFFFFF&} {\an8} {\fad(...)} etc.
     * - remove comandos de desenho (drawing) e suas coordenadas
     * - converte \N e \n em quebras de linha
     */
    public static function cleanAssText(string $text): string
    {
        // Remove blocos de override completos {\...}
        $text = preg_replace('/\{[^}]*\}/', '', $text) ?? $text;

        // Remove tags com chaves não fechadas no fim (malformadas)
        $text = preg_replace('/\{[^}]*$/', '', $text) ?? $text;

        // Quebras de linha do ASS → newline real
        $text = str_replace(['\\N', '\\n'], "\n", $text);

        // Remove qualquer tag residual com barra (ex: \b1, \i0, \fs20 sobrando)
        $text = preg_replace('/\\\\[a-zA-Z]+[0-9.#&()a-fA-F,]* ?/', '', $text) ?? $text;

        // Blocos de desenho: linhas só com coordenadas "m 0 0 l 100 100 ..."
        $lines = explode("\n", $text);
        $lines = array_filter($lines, function (string $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                return false;
            }

            // só números, espaços e letras m/l/b/s (path commands)
            return ! preg_match('/^[mlbs]?( [\d.\-]+){2,}$/i', $trimmed);
        });

        return trim(implode("\n", array_map('trim', $lines)));
    }

    /**
     * "00:01:02,500" → 62.5
     */
    private static function timeToSeconds(string $time): float
    {
        $time = str_replace(',', '.', $time);
        [$h, $m, $s] = explode(':', $time);

        return (int) $h * 3600 + (int) $m * 60 + (float) $s;
    }

    /**
     * "0:01:02.50" (ASS/SSA, centésimos) → 62.5
     */
    private static function assTimeToSeconds(string $time): float
    {
        if (! preg_match('/(\d+):(\d{1,2}):(\d{1,2})[.,](\d{1,2})/', $time, $m)) {
            return 0.0;
        }

        return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3] + ((int) $m[4]) / 100;
    }
}
