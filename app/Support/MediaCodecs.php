<?php

namespace App\Support;

use App\Services\HardwareStatus;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Catálogo de compressão de Multimídia (Configurações → Multimídia) e fonte
 * única dos argumentos ffmpeg das exportações: vídeo 1 pass por quantizador
 * (CRF/CQ) com preset mais rápido, áudio MP3/FLAC/WAV/AAC.
 *
 * Padrão do sistema: x264 + MP4 + qualidade Normal (Q24); áudio FLAC,
 * 48000 Hz, 16 bits.
 */
final class MediaCodecs
{
    /** Codecs de vídeo por id: encoder + rótulo + particularidades. */
    public const VIDEO_CODECS = [
        'x264' => ['label' => 'X264', 'encoder' => 'libx264'],
        'x264-10bits' => ['label' => 'X264 10 bits', 'encoder' => 'libx264', 'pix_fmt' => 'yuv420p10le'],
        'x265' => ['label' => 'X265 (HEVC)', 'encoder' => 'libx265'],
        'x265-10bits' => ['label' => 'X265 10 bits (HEVC)', 'encoder' => 'libx265', 'pix_fmt' => 'yuv420p10le'],
        'av1' => ['label' => 'AV1 (SVT)', 'encoder' => 'libsvtav1'],
        'av1-10bits' => ['label' => 'AV1 10 bits (SVT)', 'encoder' => 'libsvtav1', 'pix_fmt' => 'yuv420p10le'],
        // NVENC: exclusivos de GPU NVIDIA (h264_nvenc/hevc_nvenc do ffmpeg)
        'h264_nvenc' => ['label' => 'H264 NVENC (NVIDIA)', 'encoder' => 'h264_nvenc', 'nvenc' => true],
        'hevc_nvenc' => ['label' => 'H265 NVENC (NVIDIA)', 'encoder' => 'hevc_nvenc', 'nvenc' => true],
    ];

    /** Contêiner de saída. */
    public const VIDEO_CONTAINERS = [
        'mp4' => 'MP4',
        'mkv' => 'MKV',
    ];

    /** Qualidade em quantizador (1 pass; menor = melhor/maior arquivo). */
    public const VIDEO_QUALITIES = [
        'low' => 28,
        'normal' => 24,
        'high' => 20,
    ];

    /** Codecs de áudio por id. */
    public const AUDIO_CODECS = [
        'mp3' => ['label' => 'MP3', 'encoder' => 'libmp3lame', 'lossy' => true],
        'flac' => ['label' => 'FLAC', 'encoder' => 'flac'],
        'wav' => ['label' => 'WAV (PCM)', 'encoder' => 'pcm'],
        'aac' => ['label' => 'AAC', 'encoder' => 'aac', 'lossy' => true],
        'opus' => ['label' => 'Opus', 'encoder' => 'libopus', 'lossy' => true],
    ];

    public const AUDIO_BITRATES = ['96k', '128k', '192k', '256k', '320k'];

    public const AUDIO_SAMPLE_RATES = [32000, 44100, 48000, 96000];

    /** Profundidade (bits) dos codecs sem perda. */
    public const AUDIO_BIT_DEPTHS = [16, 24];

    /**
     * Formatos do diálogo "Salvar áudio" do editor (regra do dono,
     * 06/11/2026): id → codec/container/extensão. MKA (Matroska) aceita
     * vários codecs — o escolhido no diálogo.
     */
    public const AUDIO_EXPORT_FORMATS = [
        'flac' => ['label' => 'FLAC', 'codec' => 'flac', 'container' => 'matroska', 'ext' => 'flac'],
        'wav' => ['label' => 'WAV', 'codec' => 'wav', 'container' => 'matroska', 'ext' => 'wav'],
        'mp3' => ['label' => 'MP3', 'codec' => 'mp3', 'container' => 'matroska', 'ext' => 'mp3'],
        'm4a' => ['label' => 'MP4', 'codec' => 'aac', 'container' => 'mp4', 'ext' => 'm4a'],
        'mka' => ['label' => 'MKA', 'codec' => null, 'container' => 'matroska', 'ext' => 'mka'],
    ];

    /** Codecs do contêiner MKA (escolha do usuário no diálogo). */
    public const MKA_CODECS = ['aac', 'flac', 'mp3', 'opus'];

    /**
     * Normaliza as opções do diálogo "Salvar áudio" (formato, codec, kHz,
     * kbps, bits) em parâmetros seguros de ffmpeg — qualquer valor fora da
     * lista cai no padrão (FLAC 48 kHz).
     *
     * @return array{format: string, codec: string, container: string, ext: string, sample_rate: int, bitrate: string, bit_depth: int}
     */
    public static function audioExportOptions(array $input): array
    {
        $format = is_string($input['format'] ?? null) && isset(self::AUDIO_EXPORT_FORMATS[$input['format']])
            ? $input['format']
            : 'flac';
        $spec = self::AUDIO_EXPORT_FORMATS[$format];

        $codec = $spec['codec'];
        if ($codec === null) {
            // MKA: codec é escolha do usuário
            $codec = is_string($input['codec'] ?? null) && in_array($input['codec'], self::MKA_CODECS, true)
                ? $input['codec']
                : 'aac';
        }

        $sampleRate = in_array((int) ($input['sample_rate'] ?? 0), self::AUDIO_SAMPLE_RATES, true)
            ? (int) $input['sample_rate']
            : 48000;
        // libopus só suporta 16/24/48 kHz — clamp para 48k
        if ($codec === 'opus' && ! in_array($sampleRate, [16000, 24000, 48000], true)) {
            $sampleRate = 48000;
        }

        return [
            'format' => $format,
            'codec' => $codec,
            'container' => $spec['container'],
            'ext' => $spec['ext'],
            'sample_rate' => $sampleRate,
            'bitrate' => in_array($input['bitrate'] ?? null, self::AUDIO_BITRATES, true)
                ? (string) $input['bitrate']
                : '192k',
            'bit_depth' => in_array((int) ($input['bit_depth'] ?? 0), self::AUDIO_BIT_DEPTHS, true)
                ? (int) $input['bit_depth']
                : 16,
        ];
    }

    public const DEFAULTS = [
        'video_codec' => 'x264',
        'video_container' => 'mp4',
        'video_quality' => 'normal',
        'audio_codec' => 'flac',
        'audio_bitrate' => '192k',
        'audio_sample_rate' => 48000,
        'audio_bit_depth' => 16,
    ];

    /** @return array<string, string> id => rótulo (NVENC filtrado sem GPU) */
    public static function videoCodecOptions(bool $withNvenc = true): array
    {
        $options = [];
        foreach (self::VIDEO_CODECS as $id => $codec) {
            if (! empty($codec['nvenc']) && ! $withNvenc) {
                continue;
            }
            $options[$id] = $codec['label'];
        }

        return $options;
    }

    /**
     * Argumentos ffmpeg do encoder de vídeo: 1 pass por quantizador com o
     * preset mais rápido (arquivo maior em troca de velocidade — decisão do
     * dono do projeto).
     *
     * @return array<int, string>
     */
    public static function videoEncoderArgs(string $codec, string $quality): array
    {
        $config = self::VIDEO_CODECS[$codec] ?? self::VIDEO_CODECS[self::DEFAULTS['video_codec']];
        $quantizer = (string) (self::VIDEO_QUALITIES[$quality] ?? self::VIDEO_QUALITIES['normal']);

        $args = ['-c:v', $config['encoder']];

        if (! empty($config['nvenc'])) {
            // p1 = preset mais rápido do NVENC; VBR por CQ com cap de taxa 0
            return array_merge($args, ['-preset', 'p1', '-rc', 'vbr', '-cq', $quantizer, '-b:v', '0']);
        }

        if ($config['encoder'] === 'libsvtav1') {
            // SVT-AV1: preset 8-13, maior = mais rápido (10 prioriza velocidade)
            $args = array_merge($args, ['-preset', '10', '-crf', $quantizer]);
        } else {
            // libx264/libx265: ultrafast = máxima velocidade (arquivo grande)
            $args = array_merge($args, ['-preset', 'ultrafast', '-crf', $quantizer]);
        }

        if (! empty($config['pix_fmt'])) {
            $args = array_merge($args, ['-pix_fmt', $config['pix_fmt']]);
        }

        return $args;
    }

    /**
     * Argumentos ffmpeg do encoder de áudio. MP4 não aceita FLAC/WAV: a
     * trilha cai para AAC 256k (mesma regra avisada na tela de Multimídia).
     *
     * @return array<int, string>
     */
    public static function audioEncoderArgs(string $codec, string $container, string $bitrate, string $sampleRate, string $bitDepth): array
    {
        $lossless = in_array($codec, ['flac', 'wav'], true) && $container === 'mp4';
        $codec = $lossless ? 'aac' : $codec;

        $config = self::AUDIO_CODECS[$codec] ?? self::AUDIO_CODECS[self::DEFAULTS['audio_codec']];

        if ($codec === 'wav') {
            $encoder = ((int) $bitDepth) === 24 ? 'pcm_s24le' : 'pcm_s16le';
        } else {
            $encoder = $config['encoder'];
        }

        $args = ['-c:a', $encoder];

        if (! empty($config['lossy'])) {
            $args = array_merge($args, ['-b:a', in_array($bitrate, self::AUDIO_BITRATES, true) ? $bitrate : '256k']);
        }

        $args = array_merge($args, ['-ar', (string) (in_array((int) $sampleRate, self::AUDIO_SAMPLE_RATES, true) ? (int) $sampleRate : 48000)]);

        return $args;
    }

    /** Extensão do arquivo do codec de áudio. */
    public static function audioExtension(string $codec): string
    {
        return match ($codec) {
            'mp3' => 'mp3',
            'wav' => 'wav',
            'aac' => 'm4a',
            default => 'flac',
        };
    }

    /** Extensão do arquivo de vídeo pelo contêiner. */
    public static function videoExtension(string $container): string
    {
        return $container === 'mkv' ? 'mkv' : 'mp4';
    }

    /**
     * Preferências de Multimídia do usuário já resolvidas com padrões.
     *
     * @return array{video_codec: string, video_container: string, video_quality: string, audio_codec: string, audio_bitrate: string, audio_sample_rate: string, audio_bit_depth: string}
     */
    public static function forUser($user): array
    {
        $repository = app(SettingsRepository::class);
        $keys = [
            'video_codec' => SettingKeys::VIDEO_CODEC,
            'video_container' => SettingKeys::VIDEO_CONTAINER,
            'video_quality' => SettingKeys::VIDEO_QUALITY,
            'audio_codec' => SettingKeys::AUDIO_CODEC,
            'audio_bitrate' => SettingKeys::AUDIO_BITRATE,
            'audio_sample_rate' => SettingKeys::AUDIO_SAMPLE_RATE,
            'audio_bit_depth' => SettingKeys::AUDIO_BIT_DEPTH,
        ];

        $values = [];
        foreach ($keys as $key => $settingKey) {
            $values[$key] = (string) $repository->get($user, $settingKey, (string) self::DEFAULTS[$key]);
        }

        return $values;
    }

    /**
     * GPU NVIDIA presente com NVENC no ffmpeg do sistema? (nvidia-smi via
     * HardwareStatus + encoders do binário; cache de 1 dia.)
     */
    public static function nvencAvailable(): bool
    {
        return Cache::remember('fishdub.nvenc.available', now()->addDay(), function () {
            if (app()->runningUnitTests()) {
                return false;
            }

            $gpus = app(HardwareStatus::class)->snapshot()['gpus'] ?? [];
            if ($gpus === []) {
                return false;
            }

            $process = new Process([(string) config('fishdub.ffmpeg', 'ffmpeg'), '-hide_banner', '-encoders']);
            $process->setTimeout(15);
            $process->run();

            return str_contains($process->getOutput(), 'h264_nvenc');
        });
    }
}
