<?php

namespace App\Services\Music;

use App\Models\Song;

/**
 * Monta o `letra_ptbr.txt` que entra no node 5 do workflow YuE2 (campo
 * `lyrics`) — mesmo formato do skill /cover (GUIA §6 do módulo):
 *
 * - tags de seção `[verse]`/`[pre-chorus]`/… antes dos versos da grade;
 *   repetir a tag quando a seção volta ([chorus] duas vezes é padrão);
 * - `/` na coluna pt-BR da grade vira quebra de linha real (frase separada —
 *   a forma suportada de dividir a melodia);
 * - vírgula solta no início de linha removida (ruído para o modelo);
 * - a última linha com tag `[outro]` ancora o desfecho contra o "delírio de
 *   cauda" (REGRAS §7 do módulo).
 */
class LyricsBuilder
{
    public function build(Song $song): string
    {
        $out = [];
        $previousTag = null;

        foreach ($song->lines()->get() as $line) {
            $tag = trim((string) $line->section_tag);

            if ($tag !== '' && $tag !== $previousTag) {
                $out[] = '['.$tag.']';
            }
            $previousTag = $tag;

            // `/` = quebra de linha real na coluna pt-BR
            foreach (explode('/', str_replace("\r\n", '/', str_replace("\n", '/', (string) $line->lyrics_pt))) as $part) {
                $part = trim($part);
                // vírgula solta no início de linha (ruído pro modelo)
                $part = preg_replace('/^,\s*/', '', $part) ?? $part;
                if ($part !== '') {
                    $out[] = $part;
                }
            }
        }

        return implode("\n", $out);
    }
}
