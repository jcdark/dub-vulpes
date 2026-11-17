<?php

namespace App\Services\Sts;

use App\Models\Voice;
use App\Services\LocalModelManager;
use App\Services\RunnerUnavailableException;
use App\Support\EnginePaths;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * STS local via Seed-VC V2 (hubert-bsqvae-small: AR + CFM). Roda em sidecar
 * próprio (porta 8766, venv dedicada) com o mesmo contrato /models/* do
 * ai-runner — por isso reaproveita o LocalModelManager apontando para a URL
 * do seedvc. Devolve o caminho absoluto do wav gerado (a conversão para mp3
 * é responsabilidade do chamador).
 */
class SeedVcSts implements StsProvider
{
    public function name(): string
    {
        return 'seed_vc';
    }

    /**
     * Parâmetros de inferência DESTA engine (config/engines.php →
     * sts.seed_vc.params) — cada engine de STS usa a sua própria.
     *
     * @return array<string, mixed>
     */
    protected function params(): array
    {
        return (array) config('engines.sts.seed_vc.params', []);
    }

    public function isReady(): bool
    {
        try {
            return $this->manager()->healthy();
        } catch (\Throwable) {
            return false;
        }
    }

    public function installed(): bool
    {
        return EnginePaths::seedVcInstalled();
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

        $tempDir = storage_path('app/tmp/seedvc-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new RuntimeException('Falha ao criar diretório temporário.');
        }

        // Overrides da calibração do usuário por cima dos padrões da config;
        // stream_output fica travado (o wrapper do upstream só entrega áudio
        // com true) e ignora qualquer valor vindo de fora
        $calibration = [...$this->params(), ...$params];
        $calibration['stream_output'] = $this->params()['stream_output'] ?? true;

        try {
            $wavPath = $tempDir.DIRECTORY_SEPARATOR.'converted.wav';

            try {
                $this->manager()->convert([
                    'audio_path' => $audioPath,
                    'reference_path' => $reference,
                    'out_path' => $wavPath,
                    ...$calibration,
                ]);
            } catch (ConnectionException $e) {
                throw new RunnerUnavailableException(
                    'Serviço Seed-VC não ficou disponível — o início automático falhou. '
                    .'Consulte storage/logs/seedvc.log. ('.$e->getMessage().')',
                );
            }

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

    protected function manager(): LocalModelManager
    {
        return app(LocalModelManager::class, [
            'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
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
