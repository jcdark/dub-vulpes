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
 * Motor TTS local OmniVoice (k2-fsa, Apache 2.0) via sidecar dedicado
 * (porta 8767, venv própria em engines/omnivoice — o pacote exige
 * transformers>=5.3, incompatível com a venv do ai-runner): clonagem
 * zero-shot a partir do clipe de referência canônico (600+ idiomas).
 * O modelo devolve wav 24 kHz; converte para mp3 128k com ffmpeg.
 */
class OmnivoiceProvider implements TtsProvider
{
    protected ?User $contextUser = null;

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
    }

    public function name(): string
    {
        return 'omnivoice';
    }

    public function styles(): array
    {
        // O OmniVoice não tem presets de emoção — clone fiel da referência
        return ['normal' => 'Normal'];
    }

    public function isConfigured(?User $user): bool
    {
        return $this->manager()->healthy();
    }

    public function installed(): bool
    {
        return EnginePaths::omnivoiceInstalled();
    }

    public function assertVoice(Voice $voice): void
    {
        if (! $voice->reference_audio_path) {
            throw new VoiceNotBoundException('omnivoice');
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        $this->assertVoice($voice);

        $reference = Storage::disk('public')->path($voice->reference_audio_path);
        if (! is_file($reference)) {
            throw new VoiceNotBoundException('omnivoice');
        }

        $tempDir = storage_path('app/tmp/omnivoice-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário.');
        }

        try {
            $wavPath = $tempDir.DIRECTORY_SEPARATOR.'out.wav';

            $this->manager()->ttsWith('omnivoice', [
                'text' => $text,
                'language' => (string) config('fishdub.chatterbox_language', 'pt'),
                'reference_path' => $reference,
                // Transcrição do clipe de referência: melhora a clonagem; sem
                // ela o Whisper embutido do próprio modelo transcreve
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

    /** Manager apontado ao sidecar dedicado do OmniVoice (porta 8767). */
    private function manager(): LocalModelManager
    {
        return app(LocalModelManager::class, [
            'baseUrl' => rtrim((string) config('fishdub.omnivoice_url'), '/'),
        ]);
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
