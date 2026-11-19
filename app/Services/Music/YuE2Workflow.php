<?php

namespace App\Services\Music;

/**
 * Builder do workflow YuE2 no formato API do ComfyUI — espelha os 10 nodes
 * de `cover_yue2_vocal_a_api.json` (GUIA §5 do módulo, validado na máquina
 * do dono). Variantes:
 *
 * 1. cover() — os 10 nodes (node 4 = SheetSage2AudioToABC do áudio);
 * 2. cover com partitura editada (use_score) — SEM o node 4, `abc` = string;
 * 3. scoreOnly() — nodes 1/2/3/4 apenas (job de partitura da S4).
 *
 * Campos OBRIGATÓRIOS do node 5 (HTTP 400 sem eles): temperature, top_p,
 * top_k, repetition_penalty (REGRAS §7 do módulo).
 */
class YuE2Workflow
{
    public const CHECKPOINT = 'yue2_3b_int8_convrot.safetensors';

    public const ENCODER = 'sheetsage2_bf16.safetensors';

    /**
     * Cover padrão (S3) ou com partitura editada ($abc como string).
     *
     * @return array<string, mixed>
     */
    public static function cover(array $p): array
    {
        $abcInput = $p['abc'] ?? ['4', 0];

        return [
            '1' => self::checkpointLoader(),
            '2' => self::audioEncoderLoader(),
            '3' => self::loadAudio((string) $p['audio']),
            '4' => self::sheetSage2(),
            '5' => self::generateMusic($p, $abcInput),
            '6' => [
                'class_type' => 'ConditioningZeroOut',
                'inputs' => ['conditioning' => ['5', 0]],
            ],
            '7' => [
                'class_type' => 'EmptyYuE2LatentAudio',
                'inputs' => ['seconds' => ['5', 1], 'batch_size' => 1],
            ],
            '8' => self::kSampler($p, seed: (int) $p['seed']),
            '9' => [
                'class_type' => 'VAEDecodeAudio',
                'inputs' => ['samples' => ['8', 0], 'vae' => ['1', 2]],
            ],
            '10' => [
                'class_type' => 'SaveAudioMP3',
                'inputs' => [
                    'audio' => ['9', 0],
                    'filename_prefix' => (string) ($p['filename_prefix'] ?? 'fishdub/yue2_cover'),
                    'quality' => '320k',
                ],
            ],
        ];
    }

    /**
     * Só partitura (S4): nodes 1/2/3/4 — o ABC sai na saída do node 4.
     *
     * @return array<string, mixed>
     */
    public static function scoreOnly(array $p): array
    {
        return [
            '1' => self::checkpointLoader(),
            '2' => self::audioEncoderLoader(),
            '3' => self::loadAudio((string) $p['audio']),
            '4' => self::sheetSage2((string) ($p['mode'] ?? 'melody')),
        ];
    }

    private static function checkpointLoader(): array
    {
        return [
            'class_type' => 'CheckpointLoaderSimple',
            'inputs' => ['ckpt_name' => self::CHECKPOINT],
        ];
    }

    private static function audioEncoderLoader(): array
    {
        return [
            'class_type' => 'AudioEncoderLoader',
            'inputs' => ['audio_encoder_name' => self::ENCODER],
        ];
    }

    private static function loadAudio(string $audio): array
    {
        return [
            'class_type' => 'LoadAudio',
            'inputs' => ['audio' => $audio],
        ];
    }

    private static function sheetSage2(string $mode = 'melody'): array
    {
        return [
            'class_type' => 'SheetSage2AudioToABC',
            'inputs' => [
                'audio_encoder' => ['2', 0],
                'audio' => ['3', 0],
                'mode' => $mode,
            ],
        ];
    }

    /**
     * @param  string|array<int, mixed>  $abcInput  referência ['4', 0] ou string de partitura editada
     * @return array<string, mixed>
     */
    private static function generateMusic(array $p, string|array $abcInput): array
    {
        return [
            'class_type' => 'YuE2GenerateMusic',
            'inputs' => [
                'clip' => ['1', 1],
                'style' => (string) $p['style'],
                'lyrics' => (string) $p['lyrics'],
                'abc' => $abcInput,
                'seed' => (int) $p['seed'],
                'mode' => (string) ($p['mode'] ?? 'melody'),
                'max_duration' => (float) $p['max_duration'],
                'temperature' => (float) $p['temperature'],
                'top_p' => (float) $p['top_p'],
                'top_k' => (int) $p['top_k'],
                'repetition_penalty' => (float) $p['repetition_penalty'],
            ],
        ];
    }

    private static function kSampler(array $p, int $seed): array
    {
        return [
            'class_type' => 'KSampler',
            'inputs' => [
                'model' => ['1', 0],
                'positive' => ['5', 0],
                'negative' => ['6', 0],
                'latent_image' => ['7', 0],
                'seed' => $seed,
                'steps' => (int) $p['steps'],
                'cfg' => (float) $p['cfg'],
                'sampler_name' => (string) $p['sampler'],
                'scheduler' => (string) $p['scheduler'],
                'denoise' => 1.0,
            ],
        ];
    }
}
