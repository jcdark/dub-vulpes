<?php

namespace App\Console\Commands;

use App\Support\EnginePaths;
use App\Support\GpuPolicy;
use App\Support\HfToken;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Sobre o sidecar OmniVoice (k2-fsa — TTS zero-shot multilíngue com
 * clonagem): servidor dedicado em engines/omnivoice com venv própria
 * (instalado por `fish:engines --install=omnivoice`), contrato idêntico ao
 * ai-runner. Venv separada porque o omnivoice exige transformers>=5.3,
 * incompatível com o qwen-tts da venv principal. Os pesos baixam do
 * Hugging Face na primeira carga. Primeiro plano; Ctrl+C encerra.
 */
class FishOmnivoiceCommand extends Command
{
    protected $signature = 'fish:omnivoice {--port= : porta do sidecar (padrão: config fishdub.omnivoice_url)}';

    protected $description = 'Sobe o sidecar OmniVoice (TTS local)';

    public function handle(): int
    {
        $home = EnginePaths::omnivoiceHome();
        $python = EnginePaths::venvPython($home);

        if (! is_dir($home) || ! is_file($python)) {
            $this->error('OmniVoice não instalado em '.$home);
            $this->line('Rode: php artisan fish:engines --install=omnivoice');

            return self::FAILURE;
        }

        $port = (int) ($this->option('port') ?: parse_url((string) config('fishdub.omnivoice_url'), PHP_URL_PORT) ?: 8767);

        $this->info('Sidecar OmniVoice em 127.0.0.1:'.$port.' — Ctrl+C para encerrar');

        $process = new Process(
            [$python, resource_path('python'.DIRECTORY_SEPARATOR.'omnivoice_server.py')],
            $home,
            [
                'FISHDUB_OMNIVOICE_HOME' => $home,
                'FISHDUB_OMNIVOICE_PORT' => (string) $port,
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
