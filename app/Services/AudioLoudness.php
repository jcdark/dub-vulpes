<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Normalização de loudness EBU R128 (duas passadas) — deixa TODOS os
 * áudios do app no mesmo nível (pedido do dono, 16/11/2026: os gerados
 * por TTS e os convertidos com voz de referência saíam em volumes
 * diferentes entre si).
 *
 * Alvo -16 LUFS (padrão de fala/streaming) com pico verdadeiro de -1,5 dB
 * e faixa de loudness 11 LU. A primeira passada MEDE o arquivo e a
 * segunda aplica a normalização LINEAR com os valores medidos — sem o
 * bombeamento dinâmico do modo de passada única.
 *
 * Falha de normalização NUNCA derruba a geração: o arquivo fica como veio
 * do motor e o motivo vai para o log.
 */
class AudioLoudness
{
    public const TARGET_LUFS = -16.0;

    public const TRUE_PEAK_DB = -1.5;

    public const LOUDNESS_RANGE = 11.0;

    /**
     * Normaliza o arquivo IN PLACE (mp3 do padrão do projeto). true =
     * aplicado; false = deixou como estava (falha registrada no log).
     */
    public function normalize(string $absolutePath): bool
    {
        if (! is_file($absolutePath)) {
            return false;
        }

        try {
            $measured = $this->measure($absolutePath);
            $this->apply($absolutePath, $measured);

            return true;
        } catch (\Throwable $e) {
            Log::warning('AudioLoudness: normalização não aplicada — '.$e->getMessage());

            return false;
        }
    }

    /**
     * Passada 1: mede input_i/input_tp/input_lra/input_thresh/offset
     * (bloco JSON no stderr do loudnorm).
     *
     * @return array<string, string>
     */
    private function measure(string $path): array
    {
        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', $path,
            '-af', sprintf(
                'loudnorm=I=%s:TP=%s:LRA=%s:print_format=json',
                self::TARGET_LUFS,
                self::TRUE_PEAK_DB,
                self::LOUDNESS_RANGE,
            ),
            '-f', 'null', '-',
        ]);
        $process->setTimeout(300);
        $process->run();

        // O loudnorm imprime o bloco JSON no STDERR, no fim da execução
        if (preg_match('/\{[^{}]*"input_i"[^{}]*\}/s', $process->getErrorOutput(), $match) !== 1) {
            throw new RuntimeException('loudnorm não retornou a medição: '
                .mb_substr($process->getErrorOutput(), -300));
        }

        return json_decode($match[0], true) ?: [];
    }

    /**
     * Passada 2: aplica a normalização linear com os valores medidos e
     * re-encoda no padrão do projeto (mp3 128k), substituindo o arquivo.
     *
     * @param  array<string, string>  $measured
     */
    private function apply(string $path, array $measured): void
    {
        $af = sprintf(
            'loudnorm=I=%s:TP=%s:LRA=%s:linear=true',
            self::TARGET_LUFS,
            self::TRUE_PEAK_DB,
            self::LOUDNESS_RANGE,
        );

        // Medição completa = normalização linear (transparência); sem ela o
        // loudnorm cai no modo dinâmico (arquivo silencioso/corrompido)
        foreach (['measured_I' => 'input_i', 'measured_TP' => 'input_tp', 'measured_LRA' => 'input_lra', 'measured_thresh' => 'input_thresh', 'offset' => 'target_offset'] as $arg => $key) {
            if (isset($measured[$key]) && $measured[$key] !== '') {
                $af .= ':'.$arg.'='.$measured[$key];
            }
        }

        @mkdir(storage_path('app/tmp'), 0777, true);
        $tmp = storage_path('app/tmp/loudnorm-'.uniqid('', true).'.mp3');

        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', $path,
            '-af', $af,
            '-codec:a', 'libmp3lame', '-b:a', '128k',
            $tmp,
        ]);
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($tmp)) {
            throw new RuntimeException('ffmpeg loudnorm falhou: '.mb_substr($process->getErrorOutput(), -300));
        }

        // Windows: rename sobre arquivo existente não é garantido
        @unlink($path);
        if (! rename($tmp, $path)) {
            throw new RuntimeException('Não consegui substituir o arquivo normalizado.');
        }
    }
}
