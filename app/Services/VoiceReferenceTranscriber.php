<?php

namespace App\Services;

use App\Models\Voice;
use App\Support\GpuPolicy;
use App\Support\HfToken;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Transcreve o clipe de referência de uma voz com WhisperX
 * (`audio-split.py --transcribe`) para preencher o texto de exemplo
 * (example_text) — exigido pelas engines que clonam por referência
 * in-context: Fish Speech e Fish Drama-3.
 *
 * Mesmo mecanismo do TranscribeChapterAudio (processo Python próprio, não
 * depende do ai-runner): clipe curto (5–60 s), modelo small por velocidade.
 */
class VoiceReferenceTranscriber
{
    /** Engines que clonam por referência in-context (precisam do texto do clipe). */
    public const REQUIRES_EXAMPLE_TEXT = ['fish_speech_v1', 'fish_speech_v2', 'drama3'];

    public static function requiresExampleText(string $engine): bool
    {
        return in_array($engine, self::REQUIRES_EXAMPLE_TEXT, true);
    }

    /**
     * Garante o texto de exemplo para engines in-context: sem example_text,
     * transcreve o clipe e persiste ANTES da geração. O clipe local também é
     * garantido — voz clonada no Fish online baixa a amostra como clipe
     * canônico. Falha de transcrição é erro da geração (mensagem clara),
     * não silenciosa.
     *
     * @throws RuntimeException
     */
    public static function ensureForEngine(Voice $voice, string $engine): void
    {
        if (! self::requiresExampleText($engine) || ! empty($voice->example_text)) {
            return;
        }

        // Voz sem clipe local (clonada na nuvem): a amostra Fish/ElevenLabs
        // vira o clipe canônico antes de transcrever
        $clip = VoiceLocalClipResolver::ensure($voice);
        if ($clip === null) {
            throw new RuntimeException('A voz "'.$voice->name.'" não tem clipe de referência nem amostra disponível para a transcrição.');
        }

        $text = self::transcribe($voice);

        $voice->update(['example_text' => $text]);
    }

    /**
     * Transcreve o clipe da voz e devolve o texto (segmentos unidos).
     *
     * @throws RuntimeException
     */
    public static function transcribe(Voice $voice, string $model = 'small'): string
    {
        if (! $voice->reference_audio_path) {
            throw new RuntimeException('A voz não possui clipe de referência.');
        }

        $source = Storage::disk('public')->path($voice->reference_audio_path);
        if (! is_file($source)) {
            throw new RuntimeException('Arquivo do clipe de referência não encontrado em disco.');
        }

        $workDir = storage_path('app/tmp/voice-transcribe-'.uniqid('', true));
        if (! mkdir($workDir, 0777, true) && ! is_dir($workDir)) {
            throw new RuntimeException('Falha ao criar diretório temporário da transcrição.');
        }

        try {
            copy($source, $workDir.DIRECTORY_SEPARATOR.'input.flac');

            $process = new Process(
                [
                    (string) config('fishdub.python', 'python'),
                    realpath(resource_path('python')).DIRECTORY_SEPARATOR.'audio-split.py',
                    '--transcribe', 'input.flac',
                    '--model', $model,
                    '--language', (string) ($voice->language ?: 'pt'),
                    '--device', 'auto',
                    '--out', 'transcription.json',
                ],
                $workDir,
                [
                    'FISHDUB_HF_TOKEN' => HfToken::resolve(),
                    'FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json'),
                    'FISHDUB_GPU_POLICY' => GpuPolicy::path(),
                    'FISHDUB_MODELS_DIR' => (string) config('fishdub.models_dir'),
                    // whisperx (load_audio) usa o binário ffmpeg, que não está
                    // no PATH do sistema que o Apache (fcgid) repassa ao filho
                    'FISHDUB_FFMPEG_DIR' => self::ffmpegDir(),
                    // Sem HOME visível (Apache) o matplotlib cria cache em
                    // C:\WINDOWS\Temp e enche o stderr de warnings
                    'MPLCONFIGDIR' => storage_path('app/tmp/matplotlib'),
                ],
            );
            $process->setTimeout(900);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException('Falha na transcrição do clipe: '
                    .mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 2000));
            }

            $jsonFile = $workDir.DIRECTORY_SEPARATOR.'transcription.json';
            if (! is_file($jsonFile)) {
                throw new RuntimeException('A transcrição não gerou o arquivo de resultado.');
            }

            $payload = json_decode((string) file_get_contents($jsonFile), true) ?: [];
            $segments = $payload['segments'] ?? [];
            if ($segments === []) {
                throw new RuntimeException('A transcrição não retornou texto — confira se o clipe tem fala clara.');
            }

            $text = trim(collect($segments)
                ->map(fn ($segment) => trim((string) ($segment['text'] ?? '')))
                ->filter()
                ->implode(' '));

            if ($text === '') {
                throw new RuntimeException('A transcrição retornou texto vazio.');
            }

            return mb_substr($text, 0, 1000);
        } finally {
            self::cleanup($workDir);
        }
    }

    /**
     * Pasta do ffmpeg para o PATH do processo filho: o config traz o caminho
     * completo do binário (no CLI o PATH do usuário resolve, mas o filho do
     * HTTP herda só o PATH do sistema, sem a pasta do ffmpeg).
     */
    private static function ffmpegDir(): string
    {
        $dir = dirname((string) config('fishdub.ffmpeg', 'ffmpeg'));

        return $dir !== '.' && is_dir($dir) ? $dir : '';
    }

    private static function cleanup(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
