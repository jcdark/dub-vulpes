<?php

namespace App\Console\Commands;

use App\Support\EnginePaths;
use App\Support\GpuPolicy;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Sobe o servidor Fish Speech local (engines/fish-speech, venv própria —
 * instalado por `fish:engines --install=fish-speech`). O servidor expõe a
 * API /v1/tts consumida pelo FishSpeechLocalProvider; fica em primeiro
 * plano (Ctrl+C encerra). V1 = openaudio-s1-mini (~0,5B); V2 = s2-pro (4B,
 * recomendação oficial ≥24 GB de VRAM).
 */
class FishSpeechCommand extends Command
{
    protected $signature = 'fish:fishspeech
        {--weights=v1 : versão dos pesos (v1 = S1-mini | v2 = S2-Pro)}
        {--device= : cuda|cpu|cuda:N (padrão: política de GPU / hint do env-profile)}
        {--port= : porta do servidor (padrão: config fishdub.fishspeech)}
        {--compile : compila o modelo (subida mais lenta)}
        {--no-half : desativa fp16 no CUDA}';

    protected $description = 'Sobe o servidor Fish Speech local (TTS, uso pessoal NC)';

    public function handle(): int
    {
        // NUNCA nomear a opção como --version: o Symfony enxerga como o flag
        // global do artisan (Application::doRun), imprime a versão do Laravel
        // e sai com sucesso ANTES de executar o comando
        $version = (string) $this->option('weights');
        if (! in_array($version, ['v1', 'v2'], true)) {
            $this->error('--weights deve ser v1 ou v2.');

            return self::FAILURE;
        }

        $home = EnginePaths::fishSpeechHome();
        $python = EnginePaths::venvPython($home);

        if (! is_dir($home) || ! is_file($python)) {
            $this->error('Fish Speech não instalado em '.$home);
            $this->line('Rode: php artisan fish:engines --install=fish-speech --weights='.$version);

            return self::FAILURE;
        }

        $checkpoint = (string) config("fishdub.fishspeech.{$version}.checkpoint", 'checkpoints/openaudio-s1-mini');
        if (! is_dir($home.DIRECTORY_SEPARATOR.$checkpoint)) {
            $this->error("Pesos não encontrados em engines/fish-speech/{$checkpoint}.");
            $this->line('Rode: php artisan fish:engines --install=fish-speech --weights='.$version);

            return self::FAILURE;
        }

        $port = (int) ($this->option('port') ?: parse_url((string) config("fishdub.fishspeech.{$version}.url"), PHP_URL_PORT) ?: 8086);
        $device = (string) ($this->option('device') ?: $this->deviceHint());

        $command = [
            $python, 'tools/api_server.py',
            '--listen', "127.0.0.1:{$port}",
            '--llama-checkpoint-path', $checkpoint,
            '--decoder-checkpoint-path', str_replace('/', DIRECTORY_SEPARATOR, $checkpoint).DIRECTORY_SEPARATOR.'codec.pth',
            '--device', $device,
        ];

        if (str_starts_with($device, 'cuda') && ! $this->option('no-half')) {
            $command[] = '--half';
        }
        if ($this->option('compile')) {
            $command[] = '--compile';
        }

        $this->info("Fish Speech {$version} ({$checkpoint}) em 127.0.0.1:{$port} [{$device}] — Ctrl+C para encerrar");

        $process = new Process($command, $home, null, null, null);

        if (Process::isTtySupported()) {
            $process->setTty(true);
        }

        $process->run(fn (string $type, string $buffer) => $this->output->write($buffer));

        return $process->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }

    /** Device do servidor: índice explícito da política de GPU (cuda:N) ou
     * o hint do env-profile (T1). Em automático mantém 'cuda' genérico — a
     * venv/torch do Fish Speech é separada e a checagem de kernels é dela. */
    protected function deviceHint(): string
    {
        $index = GpuPolicy::primaryIndex();
        if ($index !== null) {
            return "cuda:{$index}";
        }

        $profile = json_decode((string) @file_get_contents(storage_path('app/env-profile.json')), true);

        return ($profile['device_hint']['chatterbox'] ?? null) === 'cpu' ? 'cpu' : 'cuda';
    }
}
