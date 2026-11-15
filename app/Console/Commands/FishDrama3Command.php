<?php

namespace App\Console\Commands;

use App\Services\LocalModelManager;
use App\Services\Tts\Drama3Provider;
use App\Support\EnginePaths;
use App\Support\GpuPolicy;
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
        {--port= : porta do servidor (padrão: config fishdub.drama3.url)}
        {--device= : índice CUDA do ggml (ordem nvidia-smi); padrão: GPU prioritária da policy}';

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

        $device = $this->option('device') !== null
            ? (int) $this->option('device')
            : $this->resolveDeviceIndex();

        // Porta e device acompanham a config corrente a cada boot (backend
        // permanece o escolhido na instalação)
        self::writeServerConfig($port, null, $device);

        $this->info('Fish Drama-3 ('.Drama3Provider::MODEL_ID.") em 127.0.0.1:{$port}"
            .($device !== null ? ' [cuda:'.$device.']' : ' [cpu]').' — Ctrl+C para encerrar');

        $process = new Process([$exe, '--config', 'drama3-server.json'], $home, null, null, null);

        if (Process::isTtySupported()) {
            $process->setTty(true);
        }

        $process->run(fn (string $type, string $buffer) => $this->output->write($buffer));

        return $process->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Device ggml (ordem CUDA) da GPU prioritária: casar o NOME da policy —
     * índice de ferramenta diverge (nvidia-smi ≠ torch/ggml, e a ordem do
     * próprio nvidia-smi muda entre boots). Fonte da ordem CUDA = /healthz
     * do runner (torch); sem runner, nvidia-smi (melhor esforço). Sem escolha
     * explícita, a de MAIOR VRAM — o GGUF drama3-small (~10,5 GB) não cabe
     * em placas de 8 GB. null = sem NVIDIA (o backend cpu da instalação).
     */
    protected function resolveDeviceIndex(): ?int
    {
        $gpus = $this->runnerGpus();
        if ($gpus === []) {
            // Runner fora do ar: o torch direto dá a mesma ordem CUDA que o
            // ggml usa — o índice do nvidia-smi (NVML) pode divergir e mandar
            // o GGUF para a placa errada (OOM visto em 15/11/2026)
            $gpus = $this->torchGpus();
        }
        if ($gpus === []) {
            $gpus = $this->nvidiaGpus();
        }

        if ($gpus === []) {
            return null;
        }

        $policy = json_decode((string) @file_get_contents(GpuPolicy::path()), true) ?? [];
        $name = $policy['primary_gpu_name'] ?? null;
        if (is_string($name) && $name !== '') {
            foreach ($gpus as $index => $gpu) {
                if (strcasecmp($gpu['name'], $name) === 0) {
                    return $index;
                }
            }
        }

        $explicit = GpuPolicy::primaryIndex();
        if ($explicit !== null && isset($gpus[$explicit])) {
            return $explicit;
        }

        $best = array_keys($gpus)[0];
        foreach ($gpus as $index => $gpu) {
            if ($gpu['vram_total_mb'] > $gpus[$best]['vram_total_mb']) {
                $best = $index;
            }
        }

        return $best;
    }

    /**
     * GPUs na ordem CUDA (a do ggml/torch) — /healthz do runner.
     *
     * @return array<int, array{name: string, vram_total_mb: int}>
     */
    protected function runnerGpus(): array
    {
        try {
            $health = app(LocalModelManager::class)->health();
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($health['gpus'] ?? [] as $gpu) {
            if (is_array($gpu) && isset($gpu['index'], $gpu['name'])) {
                $out[(int) $gpu['index']] = [
                    'name' => (string) $gpu['name'],
                    'vram_total_mb' => (int) ($gpu['total_mb'] ?? 0),
                ];
            }
        }

        return $out;
    }

    /**
     * GPUs na ordem do runtime CUDA via torch (resources/python/
     * cuda_device_order.py) — fallback quando o runner está fora do ar.
     * Esta é a ordem que o ggml/audio.cpp usa; o nvidia-smi (NVML) pode
     * divergir dela.
     *
     * @return array<int, array{name: string, vram_total_mb: int}>
     */
    protected function torchGpus(): array
    {
        $python = (string) config('fishdub.python', 'python');
        $script = resource_path('python').DIRECTORY_SEPARATOR.'cuda_device_order.py';

        if (! is_file($script)) {
            return [];
        }

        // Via cmd (shell_exec): sob o Apache-as-service o subprocesso direto
        // falha — mesmo padrão do nvidiaGpus()
        $output = shell_exec(
            '"'.addcslashes($python, '"').'" -I '.escapeshellarg($script).' 2>&1',
        );

        if (! is_string($output) || trim($output) === '') {
            return [];
        }

        // torch pode escrever warnings antes do JSON — pegar a última linha JSON
        $json = null;
        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            $candidate = trim($line);
            if ($candidate !== '' && str_starts_with($candidate, '[')) {
                $json = $candidate;
            }
        }

        $decoded = $json !== null
            ? json_decode($json, true)
            : null;

        if (! is_array($decoded)) {
            return [];
        }

        $gpus = [];
        foreach ($decoded as $gpu) {
            if (is_array($gpu) && isset($gpu['index'], $gpu['name'])) {
                $gpus[(int) $gpu['index']] = [
                    'name' => (string) $gpu['name'],
                    'vram_total_mb' => (int) ($gpu['vram_total_mb'] ?? 0),
                ];
            }
        }

        return $gpus;
    }

    /**
     * GPUs na ordem do nvidia-smi CLI — último recurso quando nem o runner
     * nem o torch respondem (essa ordem PODE divergir da CUDA; usar só se
     * não houver fonte melhor).
     *
     * @return array<int, array{name: string, vram_total_mb: int}> índice = ordem nvidia-smi
     */
    protected function nvidiaGpus(): array
    {
        // Via cmd (shell_exec): sob o Apache-as-service o nvml falha quando
        // o binário roda direto — via cmd funciona sempre (padrão do
        // HardwareStatus)
        $output = shell_exec(
            'nvidia-smi --query-gpu=name,memory.total --format=csv,noheader,nounits 2>&1',
        );

        if (! is_string($output) || trim($output) === '' || str_contains($output, 'NVML')) {
            return [];
        }

        $gpus = [];
        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            $parts = array_map('trim', explode(',', $line));
            if (count($parts) === 2 && is_numeric($parts[1])) {
                $gpus[count($gpus)] = ['name' => $parts[0], 'vram_total_mb' => (int) $parts[1]];
            }
        }

        return $gpus;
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
