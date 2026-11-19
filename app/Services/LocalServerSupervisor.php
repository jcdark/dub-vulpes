<?php

namespace App\Services;

use App\Support\ComfyuiServer;
use App\Support\EnginePaths;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Inicia automaticamente os serviços locais (ai-runner, Fish Speech v1/v2,
 * Seed-VC) quando necessário e não estão no ar — o usuário do app empacotado
 * (EXE NativePHP) não tem terminal para digitar comandos artisan.
 *
 * Sobe o comando artisan correspondente em segundo plano (start /B no
 * Windows, nohup no Linux/macOS) com log em storage/logs e um marcador em
 * storage/app/local-engines que evita dois boots simultâneos (debounce de
 * 10 min). Em testes (runningUnitTests) nunca sobe processo algum.
 */
class LocalServerSupervisor
{
    /** Janela em que um boot já disparado é considerado "em andamento". */
    protected const BOOT_DEBOUNCE_SECONDS = 600;

    /** @return 'ready'|'started'|'starting'|'unavailable' */
    public function ensureRunner(): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        if (app(LocalModelManager::class)->healthy()) {
            return 'ready';
        }

        if (! EnginePaths::runnerInstalled()) {
            return 'unavailable';
        }

        return $this->spawn('runner', ['fish:runner']);
    }

    /** @return 'ready'|'started'|'starting'|'unavailable' */
    public function ensureSeedvc(): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        if ($this->seedvcManager()->healthy()) {
            return 'ready';
        }

        if (! EnginePaths::seedVcInstalled()) {
            return 'unavailable';
        }

        return $this->spawn('seedvc', ['fish:seedvc']);
    }

    /** @return 'ready'|'started'|'starting'|'unavailable' */
    public function ensureOmnivoice(): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        if ($this->omnivoiceManager()->healthy()) {
            return 'ready';
        }

        if (! EnginePaths::omnivoiceInstalled()) {
            return 'unavailable';
        }

        return $this->spawn('omnivoice', ['fish:omnivoice']);
    }

    /** @return 'ready'|'started'|'starting'|'unavailable' */
    public function ensureFishSpeech(string $version): string
    {
        if (! in_array($version, ['v1', 'v2'], true) || ! $this->canStart()) {
            return 'unavailable';
        }

        if ($this->fishSpeechHealthy($version)) {
            return 'ready';
        }

        if (! EnginePaths::fishSpeechInstalled($version)) {
            return 'unavailable';
        }

        // --weights e não --version: o Symfony trata --version como o flag
        // global do artisan e sai sem executar o comando
        return $this->spawn('fishspeech-'.$version, ['fish:fishspeech', '--weights='.$version]);
    }

    /** @return 'ready'|'started'|'starting'|'unavailable' */
    public function ensureDrama3(): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        if ($this->drama3Healthy()) {
            return 'ready';
        }

        if (! EnginePaths::drama3Installed()) {
            return 'unavailable';
        }

        return $this->spawn('drama3', ['fish:drama3']);
    }

    /**
     * ComfyUI do módulo de músicas (engine Sing YuE2, porta 8189). Health =
     * GET /system_stats. Models ausentes → unavailable (o card da tela
     * Engines oferece o download). $device explícito (fallback de placa —
     * REGRAS §5) vira --device no boot; o debounce padrão é PULADO quando
     * device muda: re-boot legítimo do fallback.
     *
     * @return 'ready'|'started'|'starting'|'unavailable'
     */
    public function ensureComfyui(?int $device = null): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        if ($this->comfyuiHealthy()) {
            return 'ready';
        }

        if (! EnginePaths::comfyUiInstalled()) {
            return 'unavailable';
        }

        $args = ['fish:comfyui'];
        $state = ComfyuiServer::read();
        $requested = $device ?? $state['device'] ?? null;
        $current = $state['device'];

        // Re-boot legítimo para OUTRA placa: fora da janela de debounce (o
        // marker de 10 min bloquearia a mudança de device exigida pelo job)
        $relocation = $device !== null && $current !== null && $current !== $device;

        if ($relocation) {
            @unlink(storage_path('app/local-engines/comfyui.boot'));
        }

        if ($requested !== null && ($device !== null || $current !== null)) {
            $args[] = '--device='.(string) $requested;
        }

        return $this->spawn('comfyui', $args);
    }

    public function waitComfyui(?int $timeout = null): bool
    {
        return $this->wait(
            fn () => $this->comfyuiHealthy(),
            $timeout ?? (int) config('fishdub.comfyui.boot_timeout', 120),
        );
    }

    /**
     * Encerra o ComfyUI do módulo (fallback de placa ou ejeção manual):
     * mata o processo que escuta a porta configurada e remove o marcador de
     * boot. Idempotente: servidor fora do ar é sucesso silencioso.
     */
    public function stopComfyui(): bool
    {
        @unlink(storage_path('app/local-engines/comfyui.boot'));

        $port = parse_url((string) config('fishdub.comfyui.url'), PHP_URL_PORT);
        if (! is_int($port) || $port <= 0) {
            return false;
        }

        $stopped = false;
        foreach ($this->pidsListeningOn($port) as $pid) {
            $stopped = $this->killPid($pid) || $stopped;
        }

        if ($stopped) {
            Log::info('Servidor ComfyUI encerrado (porta '.$port.') — re-boot em outra placa.');
        }

        return $stopped;
    }

    protected function comfyuiHealthy(): bool
    {
        try {
            return Http::baseUrl(rtrim((string) config('fishdub.comfyui.url'), '/'))
                ->timeout(2)
                ->connectTimeout(1)
                ->get('/system_stats')
                ->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Dispara a instalação automática dos motores pendentes (comando
     * fish:engines:install-all, progresso em install-status.json).
     *
     * @return 'started'|'starting'|'unavailable'
     */
    public function startEnginesInstall(): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        return $this->spawn('engines-install', ['fish:engines:install-all']);
    }

    /**
     * Dispara a instalação MANUAL do Drama-3 (comando fish:drama3:install —
     * binários audio.cpp + CUDA runtime + GGUF drama3-small; progresso em
     * drama3-install-status.json). Nunca roda no primeiro boot: só pelo
     * botão de Configurações → Engines.
     *
     * @return 'started'|'starting'|'unavailable'
     */
    public function startDrama3Install(): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        return $this->spawn('drama3-install', ['fish:drama3:install']);
    }

    /**
     * Dispara a instalação MANUAL dos modelos do YuE2 (comando
     * fish:yue2:install — checkpoint 3B + encoder SheetSage2 do HF; o
     * ComfyUI em si é detectado/instruído, não instalado). Progresso no slot
     * `yue2` do EnginesInstallStatus (mesmo modal da tela Engines).
     *
     * @return 'started'|'starting'|'unavailable'
     */
    public function startYue2Install(): string
    {
        if (! $this->canStart()) {
            return 'unavailable';
        }

        return $this->spawn('yue2-install', ['fish:yue2:install']);
    }

    /**
     * Dispara a instalação MANUAL do Fish Speech (clone + venv + pesos da
     * versão) — botão em Configurações → Engines (auto_install=false no
     * S1-mini, decisão do dono em 29/10/2026). O status vai no slot próprio
     * da versão, isolado da instalação automática do primeiro boot.
     *
     * @return 'started'|'starting'|'unavailable'
     */
    public function startFishSpeechInstall(string $version): string
    {
        if (! in_array($version, ['v1', 'v2'], true) || ! $this->canStart()) {
            return 'unavailable';
        }

        return $this->spawn('fishspeech-'.$version.'-install', [
            'fish:engines:install-all', '--only=fish_speech_'.$version, '--slot=fish_speech_'.$version,
        ]);
    }

    /**
     * Encerra o servidor dedicado Fish Speech da versão (ejeção manual ou
     * troca de TTS): mata o processo que escuta a porta configurada, remove
     * o marcador de boot (o status sai de 'loading' na hora) e invalida o
     * cache de saúde. Idempotente: servidor fora do ar é sucesso silencioso.
     */
    public function stopFishSpeech(string $version): bool
    {
        if (! in_array($version, ['v1', 'v2'], true)) {
            return false;
        }

        @unlink(storage_path('app/local-engines/fishspeech-'.$version.'.boot'));
        Cache::forget('fishdub.health.fishspeech.'.$version);

        $port = parse_url((string) config("fishdub.fishspeech.{$version}.url"), PHP_URL_PORT);
        if (! is_int($port) || $port <= 0) {
            return false;
        }

        $stopped = false;
        foreach ($this->pidsListeningOn($port) as $pid) {
            $stopped = $this->killPid($pid) || $stopped;
        }

        if ($stopped) {
            Log::info('Servidor Fish Speech '.$version.' encerrado (porta '.$port.').');
        }

        return $stopped;
    }

    /**
     * Encerra o servidor Drama-3 (ejeção manual ou troca de TTS): mata o
     * processo que escuta a porta configurada, remove o marcador de boot e
     * invalida o cache de saúde. Idempotente: servidor fora do ar é sucesso
     * silencioso.
     */
    public function stopDrama3(): bool
    {
        @unlink(storage_path('app/local-engines/drama3.boot'));
        Cache::forget('fishdub.health.drama3');

        $port = parse_url((string) config('fishdub.drama3.url'), PHP_URL_PORT);
        if (! is_int($port) || $port <= 0) {
            return false;
        }

        $stopped = false;
        foreach ($this->pidsListeningOn($port) as $pid) {
            $stopped = $this->killPid($pid) || $stopped;
        }

        if ($stopped) {
            Log::info('Servidor Drama-3 encerrado (porta '.$port.').');
        }

        return $stopped;
    }

    /** @return int[] PIDs com a porta em LISTENING (vazio quando fora do ar). */
    protected function pidsListeningOn(int $port): array
    {
        // Em testes nunca toca em processos reais da máquina
        if (app()->runningUnitTests()) {
            return [];
        }

        $pids = [];

        if (PHP_OS_FAMILY === 'Windows') {
            exec('netstat -ano', $output, $code);
            if ($code !== 0) {
                return $pids;
            }

            foreach ((array) $output as $line) {
                // TCP    127.0.0.1:8086    0.0.0.0:0    LISTENING    24680
                if (preg_match('/^\s*TCP\s+\S+:(\d+)\s+\S+\s+LISTENING\s+(\d+)\s*$/i', (string) $line, $m)
                    && (int) $m[1] === $port
                ) {
                    $pids[] = (int) $m[2];
                }
            }

            return array_values(array_unique($pids));
        }

        @exec('lsof -t -iTCP:'.$port.' -sTCP:LISTEN 2>/dev/null', $lsof);
        foreach ((array) $lsof as $pid) {
            if (ctype_digit((string) $pid)) {
                $pids[] = (int) $pid;
            }
        }

        if ($pids === []) {
            // fuser escreve os PIDs no stderr em algumas distribuições
            @exec('fuser '.$port.'/tcp 2>&1', $fuser);
            foreach ((array) $fuser as $line) {
                foreach (preg_split('/\s+/', trim((string) $line)) as $pid) {
                    if (ctype_digit($pid)) {
                        $pids[] = (int) $pid;
                    }
                }
            }
        }

        return array_values(array_unique($pids));
    }

    protected function killPid(int $pid): bool
    {
        if ($pid <= 4) {
            return false; // nunca processos do sistema
        }

        $command = PHP_OS_FAMILY === 'Windows'
            ? 'taskkill /F /T /PID '.$pid
            : 'kill -9 '.$pid.' 2>/dev/null';
        exec($command, $output, $code);

        return $code === 0;
    }

    /** Boot disparado recentemente (marker dentro da janela de debounce):
     *  o processo pode ainda estar subindo/carregando pesos. */
    public function isBooting(string $key): bool
    {
        $marker = storage_path('app/local-engines/'.$key.'.boot');

        return is_file($marker)
            && (time() - (int) filemtime($marker)) < self::BOOT_DEBOUNCE_SECONDS;
    }

    public function waitRunner(?int $timeout = null): bool
    {
        return $this->wait(
            fn () => app(LocalModelManager::class)->healthy(),
            $timeout ?? (int) config('fishdub.boot_timeout.runner', 240),
        );
    }

    public function waitSeedvc(?int $timeout = null): bool
    {
        return $this->wait(
            fn () => $this->seedvcManager()->healthy(),
            $timeout ?? (int) config('fishdub.boot_timeout.seedvc', 600),
        );
    }

    public function waitOmnivoice(?int $timeout = null): bool
    {
        return $this->wait(
            fn () => $this->omnivoiceManager()->healthy(),
            $timeout ?? (int) config('fishdub.boot_timeout.omnivoice', 900),
        );
    }

    public function waitFishSpeech(string $version, ?int $timeout = null): bool
    {
        return $this->wait(
            fn () => $this->fishSpeechHealthy($version),
            $timeout ?? (int) config('fishdub.boot_timeout.fishspeech', 600),
        );
    }

    public function waitDrama3(?int $timeout = null): bool
    {
        return $this->wait(
            fn () => $this->drama3Healthy(),
            $timeout ?? (int) config('fishdub.boot_timeout.drama3', 600),
        );
    }

    protected function drama3Healthy(): bool
    {
        try {
            return Http::baseUrl(rtrim((string) config('fishdub.drama3.url'), '/'))
                ->timeout(2)
                ->connectTimeout(1)
                ->get('/health')
                ->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    protected function fishSpeechHealthy(string $version): bool
    {
        try {
            return Http::baseUrl((string) config("fishdub.fishspeech.{$version}.url"))
                ->timeout(2)
                ->connectTimeout(1)
                ->get('/v1/health')
                ->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    protected function seedvcManager(): LocalModelManager
    {
        return app(LocalModelManager::class, [
            'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
        ]);
    }

    protected function omnivoiceManager(): LocalModelManager
    {
        return app(LocalModelManager::class, [
            'baseUrl' => rtrim((string) config('fishdub.omnivoice_url'), '/'),
        ]);
    }

    protected function canStart(): bool
    {
        return ! app()->runningUnitTests() && (bool) config('fishdub.autostart_local', true);
    }

    /**
     * Sobe `php artisan …` destacado do processo atual (sobrevive ao fim da
     * requisição/job), redirecionando a saída para storage/logs/{key}.log.
     *
     * @param  array<int, string>  $artisanArgs
     * @return 'started'|'starting'
     */
    protected function spawn(string $key, array $artisanArgs): string
    {
        $marker = storage_path('app/local-engines/'.$key.'.boot');
        @mkdir(dirname($marker), 0777, true);

        if (is_file($marker) && (time() - (int) filemtime($marker)) < self::BOOT_DEBOUNCE_SECONDS) {
            return 'starting';
        }
        touch($marker);

        $log = storage_path('logs/'.$key.'.log');
        $command = array_merge([$this->phpBinary(), base_path('artisan')], $artisanArgs);

        if (PHP_OS_FAMILY === 'Windows') {
            $line = implode(' ', array_map(
                fn (string $part) => '"'.str_replace('"', '', $part).'"',
                $command,
            ));
            pclose(popen('cmd /c start /B "" /D "'.base_path().'" '.$line.' >> "'.$log.'" 2>&1', 'r'));
        } else {
            $line = implode(' ', array_map('escapeshellarg', $command));
            exec('cd '.escapeshellarg(base_path()).' && '.$line.' >> '.escapeshellarg($log).' 2>&1 &');
        }

        Log::info('Serviço local "'.$key.'" iniciado automaticamente (log: storage/logs/'.$key.'.log).');

        return 'started';
    }

    /** PHP do CLI: config explícita → PHP_BINARY (se for um php*) → venv do
     *  WAMP (o PHP_BINARY do Apache é o httpd.exe) → PATH. */
    protected function phpBinary(): string
    {
        foreach ([config('fishdub.php_binary'), PHP_BINARY] as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }
            if (! str_starts_with(strtolower(basename($candidate)), 'php')) {
                continue;
            }
            if (str_contains($candidate, DIRECTORY_SEPARATOR) && ! is_file($candidate)) {
                continue;
            }

            return $candidate;
        }

        // WAMP: sobe dos diretórios do httpd.exe até achar a estrutura
        // padrão …\bin\php\php*\php.exe (o PHP_BINARY do Apache é o httpd)
        if (PHP_OS_FAMILY === 'Windows') {
            $dir = dirname(PHP_BINARY);
            for ($up = 0; $up < 5; $up++) {
                $found = glob($dir.DIRECTORY_SEPARATOR.'php'.DIRECTORY_SEPARATOR.'php*'.DIRECTORY_SEPARATOR.'php.exe') ?: [];
                rsort($found, SORT_NATURAL); // maior versão instalada
                if ($found !== []) {
                    return $found[0];
                }

                $parent = dirname($dir);
                if ($parent === $dir) {
                    break;
                }
                $dir = $parent;
            }
        }

        return 'php';
    }

    protected function wait(Closure $probe, int $timeout): bool
    {
        if (app()->runningUnitTests()) {
            return false;
        }

        $deadline = time() + max(1, $timeout);

        do {
            if ($probe()) {
                return true;
            }
            sleep(2);
        } while (time() < $deadline);

        return false;
    }
}
