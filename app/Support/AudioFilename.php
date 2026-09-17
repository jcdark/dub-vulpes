<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Nome de arquivo do áudio gerado (mp3): motor + voz + estratégia + hash —
 * ex.: "Chatterbox-Multilingual-V3_Maria-Tavares_TTS+STS_66f...". O hash
 * final (uniqid) preserva a unicidade entre gerações do mesmo motor/voz.
 */
class AudioFilename
{
    /** Sufixo da estratégia só-TTS. */
    public const MODE_TTS = 'TTS';

    /** Sufixo da estratégia híbrida (timbre trocado pela voz de referência). */
    public const MODE_TTS_STS = 'TTS+STS';

    /**
     * Monta o nome do mp3: "{motor}_{voz}_{TTS|TTS+STS}_{uniqid}.mp3".
     *
     * Cada parte é ASCII (acentos transliterados), separada por "_" com
     * travessão interno, limitada para caber no limite de 255 bytes do SO.
     */
    public static function make(string $engine, string $voice, bool $withSts): string
    {
        $label = (string) config("engines.tts.{$engine}.label", $engine);

        return implode('_', [
            self::slug($label),
            self::slug($voice),
            $withSts ? self::MODE_TTS_STS : self::MODE_TTS,
            uniqid(),
        ]).'.mp3';
    }

    /** Parte do nome: ASCII, blocos alfanuméricos unidos por travessão. */
    protected static function slug(string $value): string
    {
        $slug = Str::ascii(trim($value));
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return Str::limit($slug !== '' ? $slug : 'voz', 48, '');
    }
}
