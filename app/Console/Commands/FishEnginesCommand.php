<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Gerencia os motores locais adicionais (Fish Speech / Seed-VC V2): clone
 * dos repositórios em engines/, venvs dedicadas e pesos do Hugging Face.
 * Sem --install, imprime um relatório do que está instalado.
 */
class FishEnginesCommand extends Command
{
    protected $signature = 'fish:engines
        {--install= : fish-speech|seed-vc}
        {--weights=v1 : pesos do fish-speech a baixar (v1|v2|both; v2 = S2-Pro 4B, ~16 GB)}';

    protected $description = 'Instala/verifica os motores locais Fish Speech e Seed-VC V2';

    public function handle(): int
    {
        $install = (string) $this->option('install');

        if ($install === '') {
            return $this->report();
        }

        if (! in_array($install, ['fish-speech', 'seed-vc', 'omnivoice'], true)) {
            $this->error('--install deve ser fish-speech, seed-vc ou omnivoice.');

            return self::FAILURE;
        }

        $command = [config('fishdub.python'), resource_path('python'.DIRECTORY_SEPARATOR.'setup_engines.py'), '--install', $install];
        if ($install === 'fish-speech') {
            $command[] = '--weights';
            $command[] = (string) $this->option('weights');
        }

        $process = new Process($command, base_path(), null, null, 7200);
        $process->start();

        while ($process->isRunning()) {
            $this->output->write($process->getIncrementalOutput());
            $this->output->write($process->getIncrementalErrorOutput());
            usleep(250_000);
        }

        if (! $process->isSuccessful()) {
            $this->error('Falha ao instalar '.$install.' (exit '.$process->getExitCode().')');
            $this->line(mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 2000));

            return self::FAILURE;
        }

        $this->components->info($install.' instalado.');
        $this->line($install === 'fish-speech'
            ? 'Suba o servidor com: php artisan fish:fishspeech --weights=v1'
            : 'Suba o sidecar com: php artisan fish:seedvc');

        return self::SUCCESS;
    }

    protected function report(): int
    {
        $this->line('Relatório dos motores locais adicionais:');

        $fishHome = base_path('engines'.DIRECTORY_SEPARATOR.'fish-speech');
        $this->line('- Fish Speech: '.(is_dir($fishHome) ? 'instalado' : 'não instalado'));
        if (is_dir($fishHome)) {
            $this->line('  venv: '.(is_file($this->venvPython($fishHome)) ? 'ok' : 'faltando')
                .' | pesos v1: '.(is_dir($fishHome.'/checkpoints/openaudio-s1-mini') ? 'ok' : 'faltando')
                .' | pesos v2: '.(is_dir($fishHome.'/checkpoints/s2-pro') ? 'ok' : 'faltando'));
        }

        $seedHome = base_path('engines'.DIRECTORY_SEPARATOR.'seed-vc');
        $this->line('- Seed-VC V2: '.(is_dir($seedHome) ? 'instalado' : 'não instalado'));
        if (is_dir($seedHome)) {
            $this->line('  venv: '.(is_file($this->venvPython($seedHome)) ? 'ok' : 'faltando'));
        }

        $this->newLine();
        $this->line('Instalar: php artisan fish:engines --install=fish-speech --weights=v1');
        $this->line('         php artisan fish:engines --install=seed-vc');

        return self::SUCCESS;
    }

    protected function venvPython(string $home): string
    {
        return PHP_OS_FAMILY === 'Windows'
            ? $home.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python.exe'
            : $home.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'python';
    }
}
