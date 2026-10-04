<?php

namespace App\Providers;

use App\Models\Emotion;
use App\Support\GpuPolicy;
use App\Support\HfToken;
use Illuminate\Support\Facades\Event;
use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Events\ChildProcess\ProcessExited;
use Native\Desktop\Facades\ChildProcess;
use Native\Desktop\Facades\Window;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    /**
     * Executed once the native application has been booted.
     */
    public function boot(): void
    {
        // Antes de qualquer coisa: varre php.exe órfãos de instâncias
        // anteriores (o quit do Electron no Windows não derruba 100% da
        // árvore do servidor/worker — sobrinhos ficam segurando portas).
        $this->sweepOrphanProcesses();

        // Catálogo base do banco (emoções do autocomplete "[", perfis,
        // categorias, tags): o native:migrate do desktop roda só migrations —
        // sem o seed a máquina do usuário nasce sem o catálogo. Guard pelo
        // catálogo de emoções vazio; os seeders são firstOrCreate.
        if (Emotion::count() === 0) {
            \Artisan::call('db:seed', ['--force' => true]);
        }

        Window::open()
            // A janela SEMPRE aponta para o servidor PHP interno deste
            // processo (http://127.0.0.1:{porta}). O default (url('/')) cai
            // no APP_URL do ambiente de build quando disponível — ex. o
            // https://deve... do dev com certificado autoassinado, que o
            // Electron recusa e abre tela branca.
            ->url(request()->getSchemeAndHttpHost().'/')
            // No pacote (produção) abre em tela cheia exclusiva (kiosk):
            // F11 não desfaz. No dev (native:run, APP_DEBUG=true) janela
            // normal com o tamanho abaixo.
            ->kiosk(config('app.debug') !== true)
            ->width(1280)
            ->height(748)
            ->minWidth(1024)
            ->minHeight(600)
            ->resizable()
            ->maximizable()
            // Sem a barra de menu do Windows (File/Edit/View...); Alt a revela
            ->hideMenu();

        $this->startQueueWorker();
        $this->listenRunnerEvents();
        $this->startAiRunner();
    }

    /**
     * Mata processos php.exe DO NOSSO PACOTE que sobreviveram a uma
     * instância anterior (quit/Alt+F4). Critérios: binário do pacote
     * (.../fishdub/resources/build/php/php.exe) no command line E processo
     * com mais de 20s — a instância atual (inclusive este request booted,
     * o servidor e o worker que ela sobe em seguida) tem poucos segundos,
     * então nunca é atingida. O php.exe do dev (WAMP/PhpStorm) tem outro
     * caminho e não é tocado.
     */
    protected function sweepOrphanProcesses(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        $script = <<<'PS'
            Get-CimInstance Win32_Process -Filter "Name='php.exe'" |
              Where-Object {
                $_.CommandLine -like '*fishdub*resources*build*php*php.exe*' -and
                $_.CreationDate -lt (Get-Date).AddSeconds(-20)
              } |
              ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
            PS;

        // EncodedCommand evita qualquer problema de quoting via cmd.exe
        $encoded = base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
        exec("powershell -NoProfile -EncodedCommand {$encoded}");
    }

    /**
     * Worker da fila (jobs de transcrição/geração/mixdown) subido AQUI, no
     * request "_native/api/booted" — o único momento em que este boot()
     * roda. O mecanismo padrão do vendor (queue_workers do config) dispara
     * um POST `child-process/start` na API do Electron em TODO request web,
     * e esse cliente espera até 1 hora por resposta: com o main do Electron
     * ocupado no launch, o worker único do servidor PHP trava e a janela
     * fica branca (detalhado no comentário de nativephp.queue_workers).
     */
    protected function startQueueWorker(): void
    {
        ChildProcess::artisan(
            [
                'queue:work',
                '--name=queue_default',
                '--queue=default',
                '--memory=512',
                '--timeout=3600',
                '--sleep=1',
                '--quiet',
            ],
            'queue_default',
            persistent: true,
            iniSettings: ['memory_limit' => '512M'],
        );
    }

    /**
     * Sobe o sidecar ai-runner quando o runtime Python dedicado existe na
     * máquina (o empacotamento do runtime é a T7 — download on-demand).
     * Sem ele, os motores locais ficam indisponíveis e o app segue
     * normalmente com as engines de nuvem (badge "runner inativo").
     */
    protected function startAiRunner(): void
    {
        if (! is_dir(resource_path('python'.DIRECTORY_SEPARATOR.'ai_runner'))) {
            $this->markRunner(false);

            return;
        }

        $python = $this->desktopPython();
        if ($python === null) {
            $this->markRunner(false);

            return;
        }

        // O runtime embutido (T7/M3) nasce limpo, sem as dependências do
        // runner: só suba o sidecar quando o ambiente IA já foi preparado
        // (o setup_env.py grava o profile). Sem esse marker o runner nasceria
        // morto (ImportError) — no pacote ele é preparado pelo fluxo
        // assistido de primeiro run (T7/M5). No dev (debug) o marker sempre
        // existe; o gate é só para produção.
        if (config('app.debug') !== true && ! is_file(storage_path('app/env-profile.json'))) {
            $this->markRunner(false);

            return;
        }

        ChildProcess::start(
            [$python, 'main.py'],
            alias: 'ai-runner',
            cwd: resource_path('python'.DIRECTORY_SEPARATOR.'ai_runner'),
            env: [
                'FISHDUB_RUNNER_HOST' => '127.0.0.1',
                'FISHDUB_RUNNER_PORT' => '8765',
                'FISHDUB_MODELS_DIR' => config('fishdub.models_dir'),
                'FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json'),
                'FISHDUB_GPU_POLICY' => GpuPolicy::path(),
                'FISHDUB_HF_TOKEN' => HfToken::resolve(),
            ],
            persistent: true,
        );

        $this->markRunner(true);
    }

    /**
     * Runtime Python empacotado com o app (convenção da T7:
     * resources/python-runtime). null quando não instalado ainda.
     */
    protected function desktopPython(): ?string
    {
        $candidates = PHP_OS_FAMILY === 'Windows'
            ? [base_path('resources/python-runtime/python.exe')]
            : [base_path('resources/python-runtime/bin/python')];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function listenRunnerEvents(): void
    {
        Event::listen(ProcessExited::class, function (ProcessExited $event) {
            if ($event->alias === 'ai-runner') {
                $this->markRunner(false);
            }
        });
    }

    protected function markRunner(bool $available): void
    {
        cache()->store('database')->put('fishdub.runner_available', $available, now()->addDay());
    }

    /**
     * Return an array of php.ini directives to be set.
     */
    public function phpIni(): array
    {
        return [];
    }
}
