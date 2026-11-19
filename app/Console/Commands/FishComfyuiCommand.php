<?php

namespace App\Console\Commands;

use App\Support\ComfyuiServer;
use App\Support\EnginePaths;
use App\Support\GpuPolicy;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Sobe o ComfyUI headless do módulo de músicas (engine Sing YuE2 — porta
 * 8189, extra_model_paths_cover.yaml, mesmos diretórios do skill /cover).
 * Instalação MANUAL: o app não instala o ComfyUI, só sobe o que está em
 * FISHDUB_COMFYUI_DIR. Fica em primeiro plano (Ctrl+C encerra).
 *
 * A placa é resolvida pela policy por NOME na ordem do TORCH (gpu-policy.json
 * — REGRAS §5 do módulo; o índice do nvidia-smi pode divergir da enumeração
 * CUDA), com override por --device para diagnóstico. O device usado fica no
 * estado comfyui-server.json.
 */
class FishComfyuiCommand extends Command
{
    protected $signature = 'fish:comfyui
        {--port= : porta do servidor (padrão: config fishdub.comfyui.url)}
        {--device= : índice CUDA na ordem do torch; padrão: placa principal da policy}';

    protected $description = 'Sobe o ComfyUI headless do módulo de músicas (engine YuE2, porta 8189)';

    public function handle(): int
    {
        $dir = EnginePaths::comfyUiDir();
        $python = EnginePaths::comfyUiPython();

        if (! EnginePaths::comfyUiPresent()) {
            $this->error('ComfyUI não encontrado em '.$dir.' (venv esperada: '.$python.').');
            $this->line('Instale o ComfyUI Desktop/portable e aponte FISHDUB_COMFYUI_DIR para a pasta dele.');

            return self::FAILURE;
        }

        if (! EnginePaths::comfyUiModelsInstalled()) {
            $this->error('Modelos do YuE2 ausentes no models dir do extra_model_paths_cover.yaml.');
            $this->line('Use o botão "Instalar modelos" em Configurações → Engines (ou: php artisan fish:yue2:install).');

            return self::FAILURE;
        }

        $port = (int) ($this->option('port')
            ?: parse_url((string) config('fishdub.comfyui.url'), PHP_URL_PORT)
            ?: 8189);

        $gpus = $this->torchGpus();
        if ($gpus === []) {
            $this->error('Nenhuma GPU visível para o torch (a engine YuE2 nunca roda em CPU — REGRAS §5).');

            return self::FAILURE;
        }

        $device = $this->resolveDeviceIndex($gpus, $this->option('device'));
        if ($device === null) {
            $this->error('Placa principal da policy não encontrada na ordem do torch: '
                .(GpuPolicy::primaryIndex() !== null ? 'policy primária ' : 'sem policy; ')
                .'use --device=<índice> para diagnosticar.');

            return self::FAILURE;
        }

        $name = $gpus[$device]['name'] ?? ('cuda:'.$device);
        ComfyuiServer::write($port, $device, $name);
        $this->info("ComfyUI (YuE2) em 127.0.0.1:{$port} [cuda:{$device} — {$name}] — Ctrl+C para encerrar");

        $process = new Process(
            array_filter([
                $python,
                'main.py',
                '--user-directory', $dir.DIRECTORY_SEPARATOR.'user',
                '--extra-model-paths-config', str_replace('/', DIRECTORY_SEPARATOR, (string) config('fishdub.comfyui.model_paths')),
                '--input-directory', str_replace('/', DIRECTORY_SEPARATOR, (string) config('fishdub.comfyui.input_dir')),
                '--output-directory', str_replace('/', DIRECTORY_SEPARATOR, (string) config('fishdub.comfyui.output_dir')),
                '--cuda-device', (string) $device,
                '--port', (string) $port,
            ]),
            $dir,
            null,
            null,
            null,
        );

        if (Process::isTtySupported()) {
            $process->setTty(true);
        }

        $process->run(fn (string $type, string $buffer) => $this->output->write($buffer));

        return $process->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }

    /** Device explícito (--device) ou o índice torch da placa principal da
     *  policy (casamento por NOME — índice = fallback; última: maior VRAM). */
    protected function resolveDeviceIndex(array $gpus, mixed $explicit): ?int
    {
        if ($explicit !== null && $explicit !== '' && is_numeric((string) $explicit)) {
            $index = (int) $explicit;

            return isset($gpus[$index]) ? $index : null;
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

        $candidate = GpuPolicy::primaryIndex();
        if ($candidate !== null && isset($gpus[$candidate])) {
            return $candidate;
        }

        // Sem policy (automático): GPU única é a principal direto; senão a de
        // maior VRAM (mesma regra do ai-runner para a escolha automática)
        if (count($gpus) === 1) {
            return array_key_first($gpus);
        }

        $best = array_key_first($gpus);
        foreach ($gpus as $index => $gpu) {
            if ($gpu['vram_total_mb'] > $gpus[$best]['vram_total_mb']) {
                $best = $index;
            }
        }

        return $best;
    }

    /**
     * GPUs na ordem do torch (a MESMA enumeração que o ComfyUI usa no
     * --cuda-device) via resources/python/cuda_device_order.py.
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
        // falha — mesmo padrão do FishDrama3Command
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
}
