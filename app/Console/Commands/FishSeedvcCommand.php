<?php

namespace App\Console\Commands;

use App\Support\EnginePaths;
use App\Support\GpuPolicy;
use App\Support\HfToken;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Sobre o sidecar Seed-VC V2 (STS — conversão de timbre): servidor dedicado
 * em engines/seed-vc com venv própria (instalado por `fish:engines
 * --install=seed-vc`), contrato idêntico ao ai-runner. Os checkpoints são
 * baixados do Hugging Face na primeira carga. Primeiro plano; Ctrl+C encerra.
 */
class FishSeedvcCommand extends Command
{
    protected $signature = 'fish:seedvc {--port= : porta do sidecar (padrão: config fishdub.seedvc_url)}';

    protected $description = 'Sobe o sidecar Seed-VC V2 (STS local)';

    public function handle(): int
    {
        $home = EnginePaths::seedVcHome();
        $python = EnginePaths::venvPython($home);

        if (! is_dir($home) || ! is_file($python)) {
            $this->error('Seed-VC não instalado em '.$home);
            $this->line('Rode: php artisan fish:engines --install=seed-vc');

            return self::FAILURE;
        }

        $port = (int) ($this->option('port') ?: parse_url((string) config('fishdub.seedvc_url'), PHP_URL_PORT) ?: 8766);

        $this->info('Sidecar Seed-VC V2 em 127.0.0.1:'.$port.' — Ctrl+C para encerrar');

        $process = new Process(
            [$python, resource_path('python'.DIRECTORY_SEPARATOR.'seed_vc_server.py')],
            $home,
            [
                'FISHDUB_SEED_VC_HOME' => $home,
                'FISHDUB_SEEDVC_PORT' => (string) $port,
                'FISHDUB_GPU_POLICY' => GpuPolicy::path(),
                'FISHDUB_HF_TOKEN' => (string) HfToken::resolve(),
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
