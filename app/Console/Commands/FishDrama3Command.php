<?php

namespace App\Console\Commands;

use App\Services\Tts\Drama3Provider;
use App\Support\EnginePaths;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Sobe o servidor Fish Drama-3 local (audio.cpp — instalado MANUALMENTE em
 * engines/drama3 pelo botão de Configurações → Engines ou por
 * `fish:drama3:install`). O servidor expõe a API OpenAI-style
 * /v1/audio/speech consumida pelo Drama3Provider; fica em primeiro plano
 * (Ctrl+C encerra). Backend/device são escolhidos na instalação (server.json)
 * — aqui só a porta acompanha a config corrente.
 */
class FishDrama3Command extends Command
{
    protected $signature = 'fish:drama3
        {--port= : porta do servidor (padrão: config fishdub.drama3.url)}';

    protected $description = 'Sobe o servidor Fish Drama-3 local (audio.cpp, TTS expressivo)';

    public function handle(): int
    {
        $home = EnginePaths::drama3Home();
        $exe = $home.DIRECTORY_SEPARATOR.'audiocpp_server.exe';

        if (! is_file($exe)) {
            $this->error('Drama-3 não instalado em '.$home);
            $this->line('Instale pelo botão em Configurações → Engines (ou: php artisan fish:drama3:install).');

            return self::FAILURE;
        }

        $port = (int) ($this->option('port')
            ?: parse_url((string) config('fishdub.drama3.url'), PHP_URL_PORT)
            ?: 8768);

        // Porta pode ter mudado na config desde a instalação — o server.json
        // é reescrito a cada boot com a config corrente (backend/device
        // permanecem os escolhidos na instalação)
        self::writeServerConfig($port);

        $this->info('Fish Drama-3 ('.Drama3Provider::MODEL_ID.") em 127.0.0.1:{$port} — Ctrl+C para encerrar");

        $process = new Process([$exe, '--config', 'drama3-server.json'], $home, null, null, null);

        if (Process::isTtySupported()) {
            $process->setTty(true);
        }

        $process->run(fn (string $type, string $buffer) => $this->output->write($buffer));

        return $process->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * drama3-server.json do audiocpp_server: host/porta da config corrente;
     * backend e device preservados da instalação (default cuda:0 — o install
     * grava cpu quando a máquina não tem NVIDIA). O path do modelo é
     * DIRETÓRIO: o loader escolhe o único *.gguf dentro dele.
     */
    public static function writeServerConfig(int $port, ?string $backend = null, ?int $device = null): void
    {
        $home = EnginePaths::drama3Home();
        $file = $home.DIRECTORY_SEPARATOR.'drama3-server.json';
        $existing = json_decode((string) @file_get_contents($file), true);

        $config = [
            'host' => '127.0.0.1',
            'port' => $port,
            'backend' => $backend
                ?? (is_array($existing) ? ($existing['backend'] ?? 'cuda') : 'cuda'),
            'device' => (int) ($device
                ?? (is_array($existing) ? ($existing['device'] ?? 0) : 0)),
            'models' => [
                [
                    'id' => Drama3Provider::MODEL_ID,
                    'family' => 'fish_drama3',
                    'path' => str_replace('\\', '/', $home.DIRECTORY_SEPARATOR.'models'.DIRECTORY_SEPARATOR.'drama3-small'),
                    'task' => 'tts',
                    'mode' => 'offline',
                ],
            ],
        ];

        @mkdir($home, 0777, true);
        file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
