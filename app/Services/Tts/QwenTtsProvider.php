<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Models\Voice;
use App\Services\LocalModelManager;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Support\EnginePaths;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Motor TTS local Qwen3-TTS (Apache 2.0, Base 0.6B) via sidecar ai-runner:
 * clona a voz a partir do clipe de referência canônico (generate_voice_clone).
 * O wav do modelo sai via soundfile; converte para mp3 128k com ffmpeg.
 */
class QwenTtsProvider implements TtsProvider
{
    protected ?User $contextUser = null;

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
    }

    public function name(): string
    {
        return 'qwen3';
    }

    public function styles(): array
    {
        // O modo clonagem do Qwen3 não tem presets de emoção como o Chatterbox
        return ['normal' => 'Normal'];
    }

    public function isConfigured(?User $user): bool
    {
        return app(LocalModelManager::class)->healthy();
    }

    public function installed(): bool
    {
        return EnginePaths::runnerInstalled();
    }

    public function assertVoice(Voice $voice): void
    {
        if (! $voice->reference_audio_path) {
            throw new VoiceNotBoundException('qwen3');
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        $this->assertVoice($voice);

        $reference = Storage::disk('public')->path($voice->reference_audio_path);
        if (! is_file($reference)) {
            throw new VoiceNotBoundException('qwen3');
        }

        $tempDir = storage_path('app/tmp/qwen3-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário.');
        }

        try {
            $wavPath = $tempDir.DIRECTORY_SEPARATOR.'out.wav';

            app(LocalModelManager::class)->ttsWith('qwen3', [
                'text' => $text,
                'language' => (string) config('fishdub.chatterbox_language', 'pt'),
                'reference_path' => $reference,
                // Transcrição do clipe de referência: com ela o Qwen3 usa ICL
                // (melhor clonagem); sem ela o runner cai no x_vector_only_mode
                'ref_text' => trim((string) ($voice->example_text ?? '')) ?: null,
                'out_path' => $wavPath,
            ]);

            if (! is_file($wavPath)) {
                throw new \RuntimeException('O runner não gerou o arquivo de áudio.');
            }

            // wav → mp3 128k (o mixdown/export esperam mp3 no storage)
            $mp3Path = $tempDir.DIRECTORY_SEPARATOR.'out.mp3';
            $process = new Process([
                (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', $wavPath,
                '-codec:a', 'libmp3lame', '-b:a', '128k',
                $mp3Path,
            ]);
            $process->setTimeout(120);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($mp3Path)) {
                throw new \RuntimeException('Falha ao converter wav para mp3: '.mb_substr($process->getErrorOutput(), 0, 500));
            }

            return (string) file_get_contents($mp3Path);
        } finally {
            $this->cleanup($tempDir);
        }
    }

    /** Motores locais não têm catálogo: as vozes são as canônicas do usuário. */
    public function listVoices(?User $user): array
    {
        return [];
    }

    private function cleanup(string $dir): void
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
