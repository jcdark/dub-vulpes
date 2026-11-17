<?php

namespace App\Services\Sts;

use App\Models\Voice;
use App\Services\LocalModelManager;
use App\Support\EnginePaths;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * STS local via ChatterboxVC (sidecar ai-runner). Usa o clipe de referência
 * canônico da voz como timbre-alvo; devolve o caminho absoluto do wav gerado
 * (a conversão para mp3 é responsabilidade do chamador).
 */
class ChatterboxVcSts implements StsProvider
{
    public function name(): string
    {
        return 'chatterbox_vc';
    }

    public function isReady(): bool
    {
        try {
            return app(LocalModelManager::class)->healthy();
        } catch (\Throwable) {
            return false;
        }
    }

    public function installed(): bool
    {
        return EnginePaths::runnerInstalled();
    }

    public function convert(string $audioPath, ?Voice $voice, ?string $referencePath = null, array $params = []): string
    {
        $reference = $referencePath ?? $this->voiceReferencePath($voice);
        if ($reference === null) {
            throw new RuntimeException('STS exige uma voz com clipe de referência local.');
        }

        if (! is_file($reference)) {
            throw new RuntimeException('Arquivo de referência da voz não encontrado.');
        }

        $tempDir = storage_path('app/tmp/sts-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new RuntimeException('Falha ao criar diretório temporário.');
        }

        // Knobs do ChatterboxVC: passadas do CFM (n_cfm_timesteps, default
        // upstream 10) e a força de puxão para a referência (inference_cfg_rate,
        // default upstream 0.7 — o "similarity" do Chatterbox). Runner antigo
        // ignora os campos extras sem quebrar
        $wavPath = $tempDir.DIRECTORY_SEPARATOR.'converted.wav';
        $payload = [
            'audio_path' => $audioPath,
            'reference_path' => $reference,
            'out_path' => $wavPath,
        ];

        if (isset($params['n_cfm_timesteps'])) {
            $payload['n_cfm_timesteps'] = (int) $params['n_cfm_timesteps'];
        }
        if (isset($params['inference_cfg_rate'])) {
            $payload['inference_cfg_rate'] = (float) $params['inference_cfg_rate'];
        }

        try {
            app(LocalModelManager::class)->sts($payload);

            if (! is_file($wavPath)) {
                throw new RuntimeException('O runner não gerou o arquivo convertido.');
            }

            return $wavPath;
        } catch (\Throwable $e) {
            $this->cleanup($tempDir);
            throw $e;
        }
    }

    protected function voiceReferencePath(Voice $voice): ?string
    {
        if (! $voice->reference_audio_path) {
            return null;
        }

        $reference = Storage::disk('public')->path($voice->reference_audio_path);

        return is_file($reference) ? $reference : null;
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
