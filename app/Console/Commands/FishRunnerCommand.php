<?php

namespace App\Console\Commands;

use App\Support\GpuPolicy;
use App\Support\HfToken;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Sobe o sidecar ai-runner (FastAPI/uvicorn) com o python configurado do
 * projeto (`config('fishdub.python')` — a venv da T1). Mantém o processo em
 * primeiro plano (log no console); encerre com Ctrl+C.
 */
class FishRunnerCommand extends Command
{
    protected $signature = 'fish:runner';

    protected $description = 'Sobe o sidecar ai-runner (motores locais de voz)';

    public function handle(): int
    {
        $aiDir = resource_path('python'.DIRECTORY_SEPARATOR.'ai_runner');

        if (! is_dir($aiDir)) {
            $this->error("Diretório do ai-runner não encontrado: {$aiDir}");

            return self::FAILURE;
        }

        $this->info('ai-runner em '.config('fishdub.runner_url').' (Ctrl+C para encerrar)');

        $process = new Process(
            // Caminho ABSOLUTO do script: com "main.py" relativo a linha de
            // comando do processo não expõe o diretório (o card "Modelos em
            // memória" do dashboard classifica o processo pela command line)
            [config('fishdub.python'), $aiDir.DIRECTORY_SEPARATOR.'main.py'],
            $aiDir,
            [
                'FISHDUB_MODELS_DIR' => config('fishdub.models_dir'),
                'FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json'),
                'FISHDUB_GPU_POLICY' => GpuPolicy::path(),
                'FISHDUB_HF_TOKEN' => HfToken::resolve(),
            ],
            null,
            null,
        );

        if (Process::isTtySupported()) {
            $process->setTty(true);
        }

        $process->run(fn (string $type, string $buffer) => $this->output->write($buffer));

        return $process->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }
}
