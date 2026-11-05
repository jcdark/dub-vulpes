<?php

namespace Tests\Unit;

use App\Services\SubtitleParser;
use Tests\TestCase;

/**
 * Roundtrip do SRT gerado pelo modo --transcribe: o formato escrito pelo
 * audio-split.py (format_srt_time) deve ser lido pelo parseSrt do PHP com
 * start/end/text idênticos aos do JSON de segmentos.
 */
class SubtitleParserTranscriptionTest extends TestCase
{
    public function test_parses_srt_generated_by_transcribe_mode(): void
    {
        $segments = [
            ['start' => 1.5, 'end' => 3.2, 'text' => 'Olá'],
            ['start' => 4.0, 'end' => 65.123, 'text' => 'Mundo com acentuação'],
        ];

        $lines = [];
        foreach ($segments as $i => $segment) {
            $lines[] = (string) ($i + 1);
            $lines[] = self::srtTime($segment['start']).' --> '.self::srtTime($segment['end']);
            $lines[] = $segment['text'];
            $lines[] = '';
        }
        $srt = implode("\n", $lines);

        $blocks = SubtitleParser::parseSrt($srt);

        $this->assertCount(2, $blocks);
        $this->assertSame(1.5, $blocks[0]['start']);
        $this->assertSame(3.2, $blocks[0]['end']);
        $this->assertSame('Olá', $blocks[0]['text']);
        $this->assertSame(4.0, $blocks[1]['start']);
        $this->assertSame(65.123, $blocks[1]['end']);
        $this->assertSame('Mundo com acentuação', $blocks[1]['text']);
    }

    public function test_srt_com_bom_nao_perde_o_primeiro_bloco(): void
    {
        // SRTs salvos pelo Windows costumam vir com BOM UTF-8: sem removê-lo,
        // a 1ª linha vira "\ufeff1" (não numérica) e o 1º bloco era descartado
        $srt = "\xEF\xBB\xBF1\n00:00:00,000 --> 00:00:01,030\nEu vim para pôr um fim nisto.\n\n2\n00:00:03,030 --> 00:00:04,550\nNão irei.\n";

        $blocks = SubtitleParser::parse($srt, 'srt');

        $this->assertCount(2, $blocks);
        $this->assertSame(0.0, $blocks[0]['start']);
        $this->assertSame('Eu vim para pôr um fim nisto.', $blocks[0]['text']);
        $this->assertSame('Não irei.', $blocks[1]['text']);
    }

    public function test_srt_utf16_com_bom_e_convertido(): void
    {
        $srt = mb_convert_encoding(
            "1\n00:00:00,000 --> 00:00:01,030\nEu vim para pôr um fim nisto.\n",
            'UTF-16LE',
            'UTF-8',
        );

        $blocks = SubtitleParser::parse("\xFF\xFE".$srt, 'srt');

        $this->assertCount(1, $blocks);
        $this->assertSame('Eu vim para pôr um fim nisto.', $blocks[0]['text']);
    }

    private static function srtTime(float $seconds): string
    {
        $ms = (int) round($seconds * 1000);
        $h = intdiv($ms, 3600000);
        $m = intdiv($ms % 3600000, 60000);
        $s = intdiv($ms % 60000, 1000);
        $millis = $ms % 1000;

        return sprintf('%02d:%02d:%02d,%03d', $h, $m, $s, $millis);
    }
}
