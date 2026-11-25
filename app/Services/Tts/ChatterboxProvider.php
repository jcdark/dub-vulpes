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
 * Motor TTS local Chatterbox (MIT) via sidecar ai-runner. Usa o clipe de
 * referência canônico da voz; converte o wav 24 kHz do modelo para mp3 128k
 * (padrão do projeto) com ffmpeg.
 */
class ChatterboxProvider implements TtsProvider
{
    /**
     * Presets dos 5 estilos universais para os parâmetros do Chatterbox
     * (documentados no roteiro: dramático cfg ~0.3 / exaggeration ~0.7).
     *
     * @var array<string, array{exaggeration: float, cfg_weight: float}>
     */
    protected const STYLE_PRESETS = [
        'normal' => ['exaggeration' => 0.5, 'cfg_weight' => 0.5],
        'calmo' => ['exaggeration' => 0.3, 'cfg_weight' => 0.6],
        'feliz' => ['exaggeration' => 0.65, 'cfg_weight' => 0.4],
        'dramatico' => ['exaggeration' => 0.7, 'cfg_weight' => 0.3],
        'zangado' => ['exaggeration' => 0.7, 'cfg_weight' => 0.4],
    ];

    protected ?User $contextUser = null;

    public function withUser(?User $user): static
    {
        $this->contextUser = $user;

        return $this;
    }

    public function name(): string
    {
        return 'chatterbox';
    }

    public function styles(): array
    {
        return [
            'normal' => 'Normal',
            'calmo' => 'Calmo',
            'feliz' => 'Feliz',
            'dramatico' => 'Dramático',
            'zangado' => 'Zangado',
        ];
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
            throw new VoiceNotBoundException('chatterbox');
        }
    }

    public function tts(string $text, Voice $voice, string $style): string
    {
        $this->assertVoice($voice);

        $reference = Storage::disk('public')->path($voice->reference_audio_path);
        if (! is_file($reference)) {
            throw new VoiceNotBoundException('chatterbox');
        }

        $tempDir = storage_path('app/tmp/chatterbox-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário.');
        }

        try {
            $wavPath = $tempDir.DIRECTORY_SEPARATOR.'out.wav';
            $preset = self::STYLE_PRESETS[$style] ?? self::STYLE_PRESETS['normal'];

            app(LocalModelManager::class)->tts([
                'text' => $text,
                'language' => (string) config('fishdub.chatterbox_language', 'pt'),
                'reference_path' => $reference,
                'out_path' => $wavPath,
                'exaggeration' => $preset['exaggeration'],
                'cfg_weight' => $preset['cfg_weight'],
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
