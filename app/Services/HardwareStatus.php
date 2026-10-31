<?php

namespace App\Services;

use App\Support\GpuPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Snapshot de hardware para o card do dashboard: GPU(s) com VRAM usada/total
 * (nvidia-smi), RAM e CPU (WMI do Windows). Consultar WMI/nvidia-smi custa
 * centenas de ms — as leituras ficam em cache curto para o polling da UI.
 */
class HardwareStatus
{
    private const CACHE_GPUS = 'fishdub.hardware.gpus';

    // v2: shape nova (gpus + primary_gpu num bundle). A chave antiga acima
    // morre sem leitores; mantida só para o lastKnown() legível.
    private const CACHE_GPUS_V2 = 'fishdub.hardware.gpus.v2';

    private const CACHE_RAM_CPU = 'fishdub.hardware.ram_cpu';

    private const CACHE_MODELS = 'fishdub.hardware.models';

    public function snapshot(): array
    {
        // Caches separados: nvidia-smi é barato (~0,1s) e o card de VRAM
        // acompanha gerações em curso; RAM/CPU via CIM custa ~2s por
        // contador no Windows e alimenta só o card informativo — 30s não
        // degradam a leitura e tiram o CIM do caminho do polling de 5s.
        [$ramTotalMb, $ramUsedMb, $cpuPercent] = Cache::remember(
            self::CACHE_RAM_CPU,
            now()->addSeconds(30),
            fn () => $this->ramAndCpu(),
        );

        // GPUs + índice da principal no MESMO cache de 5s (resolver a
        // principal consulta o /healthz do runner — não pode ficar fora do
        // cache no polling da UI). Sufixo v2: o cache da shape antiga (sem
        // primary_gpu) expira sozinho em vez de quebrar a leitura.
        $gpusBundle = Cache::remember(
            self::CACHE_GPUS_V2,
            now()->addSeconds(5),
            function () {
                $gpus = $this->gpus();

                return [
                    'gpus' => $gpus,
                    'primary_gpu' => $this->primaryGpuIndex($gpus),
                ];
            },
        );

        return [
            'gpus' => $gpusBundle['gpus'],
            'primary_gpu' => $gpusBundle['primary_gpu'],
            'ram' => [
                'total_mb' => $ramTotalMb,
                'used_mb' => $ramUsedMb,
            ],
            'cpu_percent' => $cpuPercent,
            'models' => Cache::remember(self::CACHE_MODELS, now()->addSeconds(5), fn () => $this->models()),
            'captured_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Último snapshot conhecido SEM computar nada (só leitura de cache): o
     * render inicial do dashboard usa isso para não bloquear a página —
     * o polling do frontend preenche/atualiza logo em seguida.
     */
    public function lastKnown(): ?array
    {
        $ramCpu = Cache::get(self::CACHE_RAM_CPU);
        $gpusBundle = Cache::get(self::CACHE_GPUS_V2);

        if ($gpusBundle === null && $ramCpu === null) {
            return null;
        }

        [$ramTotalMb, $ramUsedMb, $cpuPercent] = $ramCpu ?? [null, null, null];

        return [
            'gpus' => $gpusBundle['gpus'] ?? [],
            'primary_gpu' => $gpusBundle['primary_gpu'] ?? null,
            'ram' => [
                'total_mb' => $ramTotalMb,
                'used_mb' => $ramUsedMb,
            ],
            'cpu_percent' => $cpuPercent,
            'models' => Cache::get(self::CACHE_MODELS),
            'captured_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Modelos carregados em memória AGORA. Duas famílias:
     *
     * - Servidores dedicados (um modelo = um processo): Drama-3 e Fish Speech
     *   (audiocpp), Seed-VC e OmniVoice (venv própria) — VRAM via
     *   nvidia-smi --query-compute-apps por PID e RAM via WMI (WorkingSet);
     * - Registry do ai-runner (um processo, vários modelos): estado/device e
     *   o tamanho dos pesos vêm do /models/status do próprio runner.
     *
     * @return array<int, array{id: string, label: string, state: string, device: ?string, device_name: ?string, vram_mb: ?int, ram_mb: ?int, weights_mb: ?int}>
     */
    public function models(): array
    {
        return self::buildModelRows(
            $this->localProcesses(),
            $this->vramByPid(),
            $this->registryEngines(),
        );
    }

    /**
     * Monta as linhas do card a partir das três fontes — puro, para testar
     * sem WMI/nvidia-smi/runner.
     *
     * @param  array<int, array{pid: int, command: string, ram_mb: ?int}>  $processes
     * @param  array<int, int>  $vramByPid  PID → VRAM (MB)
     * @param  array<string, array{status: string, device: ?string, weights_bytes: ?int}>  $registry
     * @return array<int, array{id: string, label: string, state: string, device: ?string, device_name: ?string, vram_mb: ?int, ram_mb: ?int, weights_mb: ?int}>
     */
    public static function buildModelRows(array $processes, array $vramByPid, array $registry): array
    {
        $rows = [];
        $runnerUp = false;

        foreach ($processes as $proc) {
            $command = mb_strtolower($proc['command']);
            $id = self::matchEngine($command);

            if ($id === 'ai_runner') {
                $runnerUp = true;

                continue;
            }

            if ($id === null) {
                continue;
            }

            $rows[] = [
                'id' => $id,
                'label' => self::engineLabel($id),
                'state' => 'ready',
                'device' => null,
                'device_name' => null,
                'vram_mb' => $vramByPid[$proc['pid']] ?? null,
                'ram_mb' => $proc['ram_mb'],
                'weights_mb' => null,
            ];
        }

        // Registry: um processo do runner pode ter vários modelos residentes
        if ($runnerUp) {
            foreach ($registry as $engineId => $entry) {
                if (($entry['status'] ?? 'idle') === 'idle') {
                    continue;
                }

                $rows[] = [
                    'id' => $engineId,
                    'label' => self::engineLabel($engineId),
                    'state' => (string) $entry['status'],
                    'device' => $entry['device'] ?? null,
                    'device_name' => $entry['device_name'] ?? null,
                    'vram_mb' => isset($entry['vram_bytes']) && is_numeric($entry['vram_bytes'])
                        ? (int) round(((int) $entry['vram_bytes']) / 1048576)
                        : null,
                    'ram_mb' => null,
                    'weights_mb' => isset($entry['weights_bytes']) && is_numeric($entry['weights_bytes'])
                        ? (int) round(((int) $entry['weights_bytes']) / 1048576)
                        : null,
                ];
            }
        }

        return $rows;
    }

    /** Id do motor dono do processo — needle em minúsculas; null = não é nosso. */
    private static function matchEngine(string $command): ?string
    {
        // drama3 por último fragmento do config (o instalador não usa
        // drama3-server.json — só o boot do servidor)
        if (str_contains($command, 'audiocpp_server') && str_contains($command, 'drama3-server.json')) {
            return 'drama3';
        }

        return match (true) {
            str_contains($command, 'api_server.py') && str_contains($command, 'fish-speech') => 'fish_speech_v1',
            str_contains($command, 'seed_vc_server.py') => 'seed_vc',
            str_contains($command, 'omnivoice_server.py') => 'omnivoice',
            // Spawnado com cwd (boots antigos): o script entra como "main.py"
            // sem o diretório na linha de comando — casa pelo python do projeto
            str_contains($command, 'main.py')
                && (str_contains($command, 'ai_runner') || str_contains($command, 'fishdub')) => 'ai_runner',
            default => null,
        };
    }

    /** Label amigável do motor (config de tts/sts; fallback = id). */
    private static function engineLabel(string $id): string
    {
        foreach (['tts', 'sts'] as $role) {
            $label = config("engines.{$role}.{$id}.label");
            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        return $id;
    }

    /**
     * Processos locais vivos (audiocpp/python): PID, linha de comando e RAM
     * (WorkingSet) numa única consulta WMI.
     *
     * @return array<int, array{pid: int, command: string, ram_mb: ?int}>
     */
    private function localProcesses(): array
    {
        try {
            $result = Process::timeout(10)->run([
                'powershell', '-NoProfile', '-Command',
                "Get-CimInstance Win32_Process -Filter \"Name='audiocpp_server.exe' OR Name='python.exe'\" | "
                .'ForEach-Object { "$($_.ProcessId)|$($_.WorkingSetSize)|$($_.CommandLine)" }',
            ]);

            if (! $result->successful()) {
                return [];
            }

            $procs = [];
            foreach (preg_split('/\r?\n/', trim($result->output())) ?: [] as $line) {
                $parts = explode('|', $line, 3);
                if (count($parts) !== 3 || ! is_numeric($parts[0]) || ! isset($parts[2]) || $parts[2] === '') {
                    continue;
                }

                $procs[] = [
                    'pid' => (int) $parts[0],
                    'ram_mb' => is_numeric($parts[1]) ? (int) round(((int) $parts[1]) / 1048576) : null,
                    'command' => $parts[2],
                ];
            }

            return $procs;
        } catch (Throwable) {
            return [];
        }
    }

    /** VRAM por PID dos processos com contexto CUDA (MB). */
    private function vramByPid(): array
    {
        try {
            $output = shell_exec(
                'nvidia-smi --query-compute-apps=pid,used_memory --format=csv,noheader,nounits 2>&1',
            );

            if (! is_string($output) || trim($output) === '' || str_contains($output, 'NVML')) {
                return [];
            }

            $vram = [];
            foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
                $parts = array_map('trim', explode(',', $line));
                if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                    $vram[(int) $parts[0]] = (int) $parts[1];
                }
            }

            return $vram;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Estado por engine do registry do runner ([] = runner fora do ar —
     * nada residindo nele).
     *
     * @return array<string, array{status: string, device: ?string, device_name: ?string, weights_bytes: ?int}>
     */
    private function registryEngines(): array
    {
        try {
            $status = app(LocalModelManager::class)->status();
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($status ?? [] as $engineId => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $out[(string) $engineId] = [
                'status' => (string) ($entry['status'] ?? 'idle'),
                'device' => is_string($entry['device'] ?? null) ? $entry['device'] : null,
                'device_name' => is_string($entry['device_name'] ?? null) ? $entry['device_name'] : null,
                'weights_bytes' => isset($entry['weights_bytes']) && is_numeric($entry['weights_bytes'])
                    ? (int) $entry['weights_bytes'] : null,
                'vram_bytes' => isset($entry['vram_bytes']) && is_numeric($entry['vram_bytes'])
                    ? (int) $entry['vram_bytes'] : null,
            ];
        }

        return $out;
    }

    /**
     * Índice da GPU principal, para a tag do dashboard. Ordem: o /healthz do
     * runner (fonte correta — valida a arquitetura contra o torch), o índice
     * fixado na aba Hardware e, sem escolha salva, a regra do dono: uma
     * única GPU é a principal; com 2+, a de MAIOR VRAM.
     */
    private function primaryGpuIndex(array $gpus): ?int
    {
        try {
            $health = app(LocalModelManager::class)->health();
            $primary = $health['primary_gpu'] ?? null;
            if (is_int($primary)) {
                return $primary;
            }
        } catch (Throwable) {
            // runner fora do ar — segue para a policy/regra abaixo
        }

        $explicit = GpuPolicy::primaryIndex();
        if ($explicit !== null) {
            return $explicit;
        }

        if (count($gpus) === 1) {
            return 0;
        }

        $best = null;
        $bestMb = -1;
        foreach (array_values($gpus) as $index => $gpu) {
            if ($gpu['vram_total_mb'] > $bestMb) {
                $bestMb = $gpu['vram_total_mb'];
                $best = $index;
            }
        }

        return $best;
    }

    /** @return array<int, array{name: string, vram_total_mb: int, vram_used_mb: int}> */
    private function gpus(): array
    {
        try {
            // Via cmd (shell_exec): sob o Apache-as-service o nvml falha com
            // "Failed to initialize NVML: Unknown Error" quando o binário é
            // executado direto (Symfony Process) — via cmd funciona sempre.
            $output = shell_exec(
                'nvidia-smi --query-gpu=name,memory.total,memory.used --format=csv,noheader,nounits 2>&1',
            );

            if (! is_string($output) || trim($output) === '' || str_contains($output, 'NVML')) {
                return [];
            }

            $gpus = [];
            foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
                $parts = array_map('trim', explode(',', $line));
                if (count($parts) !== 3 || ! is_numeric($parts[1]) || ! is_numeric($parts[2])) {
                    continue;
                }

                // index = ordem no nvidia-smi (= índice CUDA) — o frontend
                // usa para o select da aba Hardware e as tags do dashboard
                $gpus[] = [
                    'index' => count($gpus),
                    'name' => $parts[0],
                    'vram_total_mb' => (int) $parts[1],
                    'vram_used_mb' => (int) $parts[2],
                ];
            }

            return $gpus;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int} total MB, usado MB, cpu % */
    private function ramAndCpu(): array
    {
        try {
            $result = Process::timeout(8)->run([
                'powershell', '-NoProfile', '-Command',
                '$os = Get-CimInstance Win32_OperatingSystem; '
                .'$cpu = (Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average; '
                .'"$([math]::Round($os.TotalVisibleMemorySize/1KB)) $([math]::Round(($os.TotalVisibleMemorySize-$os.FreePhysicalMemory)/1KB)) $cpu"',
            ]);

            if (! $result->successful()) {
                return [null, null, null];
            }

            $parts = preg_split('/\s+/', trim($result->output())) ?: [];

            return [
                isset($parts[0]) && is_numeric($parts[0]) ? (int) $parts[0] : null,
                isset($parts[1]) && is_numeric($parts[1]) ? (int) $parts[1] : null,
                isset($parts[2]) && is_numeric($parts[2]) ? (int) round((float) $parts[2]) : null,
            ];
        } catch (Throwable) {
            return [null, null, null];
        }
    }
}
