<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Detecta GPU/CUDA e gerencia o ambiente Python do fishDub:
 * perfil (storage/app/env-profile.json), venv dedicada e libs por perfil.
 * O --device auto do audio-split.py consome o device_hint por componente.
 */
class FishEnvCommand extends Command
{
    protected $signature = 'fish:env
        {--install : cria a venv .venv-fishdub e instala o perfil detectado}
        {--json : repassa a saída JSON do setup_env.py}';

    protected $description = 'Detecta GPU (CUDA/DirectML/CPU) e gerencia o ambiente Python do fishDub';

    public function handle(): int
    {
        $script = resource_path('python'.DIRECTORY_SEPARATOR.'setup_env.py');

        $command = [config('fishdub.python'), $script];
        if ($this->option('install')) {
            $command[] = '--install';
        }
        if ($this->option('json')) {
            $command[] = '--json';
        }

        $process = new Process(
            $command,
            base_path(),
            ['FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json')],
            null,
            $this->option('install') ? 3600 : 120,
        );

        if ($this->option('install')) {
            // instalação é longa (pip): stream de saída no console
            $process->start();

            while ($process->isRunning()) {
                $this->output->write($process->getIncrementalOutput());
                $this->output->write($process->getIncrementalErrorOutput());
                usleep(250_000);
            }
        } else {
            $process->run();
        }

        $output = $process->getOutput();

        if (! $process->isSuccessful()) {
            $this->error('Falha ao executar setup_env.py (exit '.$process->getExitCode().')');
            $this->line(mb_substr($process->getErrorOutput() ?: $output, 0, 2000));

            return self::FAILURE;
        }

        $this->line($output);

        // Perfil persistido → cache para a UI (T2 usa para avisar CPU)
        $profilePath = storage_path('app/env-profile.json');
        if (is_file($profilePath)) {
            $profile = json_decode((string) file_get_contents($profilePath), true);

            if (is_array($profile) && $profile !== []) {
                Cache::store('database')->put('fishdub.env_profile', $profile, now()->addDay());
            }
        }

        if ($this->option('install')) {
            $this->writePythonEnvIfMissing();
        }

        return self::SUCCESS;
    }

    /**
     * Aponta FISHDUB_PYTHON para o python da venv no .env (se ainda não
     * configurado), preservando comentários e conteúdo existente.
     */
    protected function writePythonEnvIfMissing(): void
    {
        $envPath = base_path('.env');
        if (! is_file($envPath)) {
            return;
        }

        $relative = PHP_OS_FAMILY === 'Windows'
            ? '.venv-fishdub/Scripts/python.exe'
            : '.venv-fishdub/bin/python';

        $absolute = base_path($relative).PHP_EOL;
        $contents = (string) file_get_contents($envPath);

        if (preg_match('/^\s*FISHDUB_PYTHON\s*=.*$/m', $contents) === 1) {
            $this->components->info('FISHDUB_PYTHON já configurado no .env — confira se aponta para a venv:');
            $this->line('  '.$absolute);

            return;
        }

        $separator = str_ends_with($contents, "\n") ? '' : "\n";
        file_put_contents($envPath, $contents.$separator."\n# Ambiente Python dedicado do fishDub\nFISHDUB_PYTHON=".$absolute);

        $this->components->info('FISHDUB_PYTHON gravado no .env apontando para a venv.');
    }
}
