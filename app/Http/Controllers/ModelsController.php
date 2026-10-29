<?php

namespace App\Http\Controllers;

use App\Jobs\BootDedicatedServer;
use App\Jobs\LoadLocalModel;
use App\Services\EngineResidency;
use App\Services\EngineUnknownException;
use App\Services\LocalModelManager;
use App\Services\LocalServerSupervisor;
use App\Services\RunnerUnavailableException;
use App\Services\Sts\StsManager;
use App\Support\EnginePaths;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

/**
 * Orquestração dos motores locais para o frontend: status de TODAS as
 * engines locais (ai-runner + servidores Fish Speech + sidecar Seed-VC) e
 * troca de engine por papel com ref-count (soltar tts de chatterbox NÃO
 * descarrega se sts ainda referencia). O roteamento é pelo 'runtime' do
 * registry config/engines.php — nunca por id de engine.
 *
 * O status é PASSIVO: nunca sobe serviço algum (consultar a tela não pode
 * ligar processos que consomem VRAM). Serviço instalado mas fora do ar =
 * 'down' ("inativo — sobe ao gerar"); o início automático acontece apenas
 * quando uma geração/conversão usa a engine (LocalServerSupervisor via
 * providers/manager).
 */
class ModelsController extends Controller
{
    public function status()
    {
        return response()->json($this->allStatus());
    }

    public function switch(Request $request)
    {
        $validated = $request->validate([
            'role' => ['required', Rule::in(['tts', 'sts'])],
            'engine' => ['required', 'string'],
        ]);

        $engine = (string) $validated['engine'];
        $role = (string) $validated['role'];
        $cacheKey = 'fishdub.models.role.'.$role;

        Cache::store('database')->put($cacheKey, $engine, now()->addDay());

        // Servidor dedicado (Fish Speech): o modelo é sempre residente no
        // processo do servidor — "carregar" aqui é subir o serviço dedicado;
        // a carga em si acontece no boot do processo.
        if ($this->runtimeOf($role, $engine) === null) {
            return response()->json($this->switchDedicated($engine));
        }

        // Ambiente IA não preparado (pacote sem o primeiro run assistido):
        // o runner morre no import (fastapi ausente) — falha rápida com
        // mensagem honesta; dev/env-profile seguem normal.
        if ($this->aiRunnerEnvironmentMissing($role, $engine)) {
            return response()->json([
                'ok' => false,
                'error' => self::AI_ENVIRONMENT_MESSAGE,
                'message' => self::AI_ENVIRONMENT_MESSAGE,
            ], 503);
        }

        // Carga em segundo plano (mesmo desenho do servidor dedicado): grava
        // o estado 'loading' e despacha o job — a request NUNCA espera o boot
        // do serviço (240–900 s) nem a carga dos pesos; o polling do card
        // acompanha até o ready. Um clique, sem recarregar nada.
        $this->startBackgroundLoad($role, $engine);

        return response()->json($this->allStatus());
    }

    /**
     * Carregar um servidor dedicado: despacha o boot pela queue (spawn fora
     * do contexto HTTP) e devolve 'loading' para a UI acompanhar pelo
     * polling — quando o processo ficar saudável, o status vira 'ready'.
     */
    private function switchDedicated(string $engine): array
    {
        $version = ['fish_speech_v1' => 'v1', 'fish_speech_v2' => 'v2'][$engine] ?? null;
        $isDrama3 = $engine === 'drama3';

        if ($version === null && ! $isDrama3) {
            return $this->allStatus();
        }

        // Engine desabilitada (enabled=false, ex.: pendente de desenvolvimento)
        // não sobe o servidor dedicado pela UI
        if (config("engines.tts.{$engine}.enabled", true) === false) {
            return $this->allStatus();
        }

        $status = $this->allStatus();

        if (($status[$engine]['status'] ?? null) === 'ready') {
            return $status;
        }

        if ($isDrama3) {
            if (! EnginePaths::drama3Installed()) {
                return $status;
            }

            // Saúde tem cache de 30s: invalida para o probe refletir o boot novo
            Cache::forget('fishdub.health.drama3');

            // Regra de residência: o servidor novo expulsa os demais TTS
            app(EngineResidency::class)->enforceSingle('tts', $engine);

            BootDedicatedServer::dispatch($engine);

            $status[$engine] = [
                'status' => 'loading',
                'roles' => ['tts'],
                'error' => null,
                'message' => 'Inicializando servidor Drama-3 — o modelo carrega no boot do processo.',
                'message_key' => 'settings.local.loading_drama3',
            ];

            return $status;
        }

        // Saúde tem cache de 30s: invalida para o probe refletir o boot novo
        Cache::forget('fishdub.health.fishspeech.'.$version);

        if (EnginePaths::fishSpeechInstalled($version)) {
            // Regra de residência: o servidor novo expulsa os demais TTS
            // (o outro Fish Speech + os modelos TTS do registry)
            app(EngineResidency::class)->enforceSingle('tts', $engine);

            BootDedicatedServer::dispatch($engine);

            $status[$engine] = [
                'status' => 'loading',
                'roles' => ['tts'],
                'error' => null,
                'message' => 'Inicializando servidor Fish Speech '.$version.' — o modelo carrega no boot do processo.',
            ];
        }

        return $status;
    }

    /**
     * Pré-carga do STS: chamado ao ABRIR o editor quando a estratégia é
     * tts_sts — despacha a carga em segundo plano (job) e responde na hora;
     * o editor acompanha pelo /models/status. Idempotente: carga em
     * andamento não despacha outra.
     */
    public function preloadSts(Request $request)
    {
        $engine = (string) app(StsManager::class)->defaultEngine($request->user());

        if ($this->runtimeOf('sts', $engine) === null) {
            return response()->json(['ok' => true, 'engine' => $engine, 'skipped' => true]);
        }

        if ($this->aiRunnerEnvironmentMissing('sts', $engine)) {
            return response()->json([
                'ok' => false,
                'engine' => $engine,
                'error' => self::AI_ENVIRONMENT_MESSAGE,
                'message' => self::AI_ENVIRONMENT_MESSAGE,
            ], 503);
        }

        $this->startBackgroundLoad('sts', $engine);

        return response()->json(['ok' => true, 'engine' => $engine, 'loading' => true]);
    }

    /**
     * Carga de engine do registry pela queue: reivindica o estado 'loading'
     * de forma atômica (duplo clique/polling concorrente não empilha carga)
     * e despacha o job que sobe o serviço e carrega os pesos fora da request.
     */
    protected function startBackgroundLoad(string $role, string $engine): void
    {
        $store = Cache::store('database');

        $claimed = $store->add(
            LoadLocalModel::loadingKey($role, $engine),
            ['started_at' => now()->timestamp],
            now()->addMinutes(LoadLocalModel::LOADING_TTL_MINUTES),
        );

        if (! $claimed) {
            return;
        }

        // Nova tentativa do usuário: erro anterior não deve ofuscar a carga
        $store->forget(LoadLocalModel::errorKey($role, $engine));

        LoadLocalModel::dispatch($engine, $role);
    }

    /**
     * Ejeção manual: descarrega a engine do registry no papel em que está
     * registrada (idempotente — fora da VRAM é no-op no sidecar). Servidor
     * dedicado (Fish Speech v1/v2): ejeção = encerrar o processo do servidor
     * (o modelo vive nele) — também idempotente.
     */
    public function eject(Request $request)
    {
        $validated = $request->validate([
            'engine' => ['required', 'string'],
            'role' => ['nullable', Rule::in(['tts', 'sts'])],
        ]);

        $engine = (string) $validated['engine'];
        $role = $validated['role']
            ?? (config("engines.tts.{$engine}") !== null ? 'tts' : null)
            ?? (config("engines.sts.{$engine}") !== null ? 'sts' : null);

        if ($role === null) {
            return response()->json(['ok' => false, 'error' => 'Engine desconhecida.'], 422);
        }

        if ($this->runtimeOf($role, $engine) === null) {
            $version = ['fish_speech_v1' => 'v1', 'fish_speech_v2' => 'v2'][$engine] ?? null;

            // Drama-3: servidor dedicado audio.cpp — ejeção encerra o processo
            if ($engine === 'drama3') {
                app(LocalServerSupervisor::class)->stopDrama3();

                return response()->json($this->allStatus());
            }

            if ($version === null) {
                return response()->json(['ok' => false, 'error' => 'Engine sem ejeção.'], 422);
            }

            app(LocalServerSupervisor::class)->stopFishSpeech($version);

            return response()->json($this->allStatus());
        }

        try {
            $this->managerFor($role, $engine)->unload($engine, $role);
        } catch (EngineUnknownException) {
            // Runner sem essa engine: nada residente — ejeção já concluída
        } catch (RunnerUnavailableException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 503);
        }

        return response()->json($this->allStatus());
    }

    /** @return array<string, mixed> status por engine id (todas as locais) */
    public function allStatus(): array
    {
        $status = [];

        try {
            $status = app(LocalModelManager::class)->status();
        } catch (RunnerUnavailableException) {
            // ai-runner inativo: NÃO sobe aqui (status é passivo) — ele sobe
            // sozinho na primeira geração que usar chatterbox/chatterbox_vc
            foreach ($this->runtimeEngines('ai_runner') as $id) {
                $status[$id] = $this->inactive('Serviço local (ai-runner) inativo.', [], 'settings.local.down_ai_runner');
            }
        }

        // Fish Speech v1/v2: servidor dedicado (php artisan fish:fishspeech)
        foreach (['v1' => 'fish_speech_v1', 'v2' => 'fish_speech_v2'] as $version => $id) {
            // Engine desabilitada (enabled=false, ex.: pendente de
            // desenvolvimento) não aparece no status — EXCETO se o servidor
            // já estiver no ar (processo legado continua visível/ejetável)
            if (config("engines.tts.{$id}.enabled", true) === false
                && ! $this->fishSpeechHealthy($version)) {
                continue;
            }

            if ($this->fishSpeechHealthy($version)) {
                $status[$id] = ['status' => 'ready', 'roles' => ['tts'], 'error' => null];

                continue;
            }

            if (! EnginePaths::fishSpeechInstalled($version)) {
                $status[$id] = [
                    'status' => 'error',
                    'roles' => [],
                    'error' => 'Engine não instalada — a instalação automática roda ao abrir Configurações → Engines.',
                    'error_key' => 'settings.local.not_installed',
                ];

                continue;
            }

            // Boot disparado e ainda na janela de debounce: o processo pode
            // estar carregando os pesos — 'loading' mantém o polling da UI
            // acompanhando até o ready (em vez de 'down' derrubar o botão)
            if (app(LocalServerSupervisor::class)->isBooting('fishspeech-'.$version)) {
                $status[$id] = [
                    'status' => 'loading',
                    'roles' => ['tts'],
                    'error' => null,
                    'message' => 'Inicializando servidor Fish Speech '.$version.' — o modelo carrega no boot do processo.',
                    'message_key' => 'settings.local.loading_fish_speech',
                    'message_params' => ['version' => $version],
                ];

                continue;
            }

            $status[$id] = $this->inactive('Servidor Fish Speech '.$version.' inativo.', ['tts'], 'settings.local.down_fish_speech', ['version' => $version]);
        }

        // Seed-VC V2: sidecar próprio com o mesmo contrato /models/*
        try {
            $status += $this->seedvcManager()->status();
        } catch (RunnerUnavailableException) {
            $status['seed_vc'] = ! EnginePaths::seedVcInstalled()
                ? [
                    'status' => 'error',
                    'roles' => [],
                    'error' => 'Engine não instalada — a instalação automática roda ao abrir Configurações → Engines.',
                    'error_key' => 'settings.local.not_installed',
                ]
                : $this->inactive('Serviço Seed-VC inativo.', ['sts'], 'settings.local.down_seed_vc');
        }

        // OmniVoice: sidecar próprio (venv dedicada) com o mesmo contrato
        try {
            $status += $this->omnivoiceManager()->status();
        } catch (RunnerUnavailableException) {
            $status['omnivoice'] = ! EnginePaths::omnivoiceInstalled()
                ? [
                    'status' => 'error',
                    'roles' => [],
                    'error' => 'Engine não instalada — a instalação automática roda ao abrir Configurações → Engines.',
                    'error_key' => 'settings.local.not_installed',
                ]
                : $this->inactive('Serviço OmniVoice inativo.', ['tts'], 'settings.local.down_omnivoice');
        }

        // Drama-3 local: servidor dedicado audio.cpp (GET /health) — status
        // passivo; a instalação é MANUAL pelo botão de Configurações → Engines
        if (config('engines.tts.drama3.enabled', true) !== false || $this->drama3Healthy()) {
            if ($this->drama3Healthy()) {
                $status['drama3'] = ['status' => 'ready', 'roles' => ['tts'], 'error' => null];
            } elseif (! EnginePaths::drama3Installed()) {
                $status['drama3'] = [
                    'status' => 'error',
                    'roles' => [],
                    'error' => 'Engine não instalada — use o botão de instalação em Configurações → Engines.',
                    'error_key' => 'settings.local.not_installed_manual',
                ];
            } elseif (app(LocalServerSupervisor::class)->isBooting('drama3')) {
                $status['drama3'] = [
                    'status' => 'loading',
                    'roles' => ['tts'],
                    'error' => null,
                    'message' => 'Inicializando servidor Drama-3 — o modelo carrega no boot do processo.',
                    'message_key' => 'settings.local.loading_drama3',
                ];
            } else {
                $status['drama3'] = $this->inactive('Servidor Drama-3 inativo.', ['tts'], 'settings.local.down_drama3');
            }
        }

        return $this->overlayLoadState($status);
    }

    /**
     * Estado da carga em segundo plano (job LoadLocalModel) por cima do
     * status do sidecar: do clique até o ready o card mostra 'loading' —
     * inclusive na janela em que o serviço ainda nem subiu (o status é
     * passivo e diria 'down'); falha registrada vira 'error' com o motivo.
     */
    protected function overlayLoadState(array $status): array
    {
        $store = Cache::store('database');

        foreach (['tts', 'sts'] as $role) {
            foreach (config("engines.{$role}", []) as $id => $config) {
                // Servidor dedicado (runtime null) tem ciclo próprio de
                // loading no switchDedicated/isBooting — não é overlay
                if (($config['runtime'] ?? null) === null) {
                    continue;
                }

                $id = (string) $id;
                $current = $status[$id]['status'] ?? null;

                if ($current === 'ready') {
                    continue;
                }

                if ($store->get(LoadLocalModel::loadingKey($role, $id)) !== null) {
                    $status[$id] = [
                        'status' => 'loading',
                        'roles' => [$role],
                        'error' => null,
                        'message' => 'Carregando modelo em segundo plano.',
                        'message_key' => 'settings.local.loading_model',
                    ];

                    continue;
                }

                $error = $store->get(LoadLocalModel::errorKey($role, $id));

                if (is_array($error) && isset($error['message'])) {
                    $status[$id] = [
                        'status' => 'error',
                        'roles' => $status[$id]['roles'] ?? [$role],
                        'error' => (string) $error['message'],
                    ];
                }
            }
        }

        return $status;
    }

    /** Instalado mas fora do ar: inativo — sobe sozinho ao gerar (sem comando). */
    private function inactive(string $message, array $roles = [], ?string $key = null, array $params = []): array
    {
        return array_filter([
            'status' => 'down',
            'roles' => $roles,
            'error' => null,
            'message' => $message.' Sobe automaticamente ao gerar com este motor.',
            'message_key' => $key,
            'message_params' => $params,
        ], static fn ($value) => $value !== null);
    }

    protected function fishSpeechHealthy(string $version): bool
    {
        // Serviço fora do ar responde com TIMEOUT (firewall) — sem cache cada
        // status custaria ~2s por versão e o dashboard virava um marasmo. 30s:
        // saúde muda raramente e o status "down" indica que o serviço sobe ao gerar
        return Cache::remember(
            'fishdub.health.fishspeech.'.$version,
            now()->addSeconds(30),
            function () use ($version) {
                try {
                    return Http::baseUrl((string) config("fishdub.fishspeech.{$version}.url"))
                        ->timeout(2)
                        ->connectTimeout(1)
                        ->get('/v1/health')
                        ->successful();
                } catch (\Throwable) {
                    return false;
                }
            },
        );
    }

    /** Saúde do servidor Drama-3 (audio.cpp, GET /health) com o mesmo cache
     *  de 30s dos demais servidores dedicados. */
    protected function drama3Healthy(): bool
    {
        return Cache::remember(
            'fishdub.health.drama3',
            now()->addSeconds(30),
            function () {
                try {
                    return Http::baseUrl(rtrim((string) config('fishdub.drama3.url'), '/'))
                        ->timeout(2)
                        ->connectTimeout(1)
                        ->get('/health')
                        ->successful();
                } catch (\Throwable) {
                    return false;
                }
            },
        );
    }

    /** Ids de engines cujo runtime (registry) é o informado, em tts + sts. */
    protected function runtimeEngines(string $runtime): array
    {
        $ids = [];

        foreach (['tts', 'sts'] as $role) {
            foreach (config("engines.{$role}", []) as $id => $config) {
                if (($config['runtime'] ?? null) === $runtime) {
                    $ids[] = (string) $id;
                }
            }
        }

        return $ids;
    }

    /** Runtime declarado no registry: 'ai_runner' | 'seedvc' | 'omnivoice' | null (servidor dedicado). */
    protected function runtimeOf(string $role, string $engine): ?string
    {
        $runtime = config("engines.{$role}.{$engine}.runtime");

        return is_string($runtime) ? $runtime : null;
    }

    /** Mensagem honesta para o card de Motores/Configurações quando o
     * ambiente IA da máquina ainda não existe (T7/M5 pendente no pacote). */
    protected const AI_ENVIRONMENT_MESSAGE =
        'O ambiente de IA local ainda não foi configurado nesta máquina — o motor ficará disponível após a configuração inicial (Configurações → Engines).';

    /**
     * Runner morre no import sem o ambiente preparado (fastapi ausente no
     * runtime embutido): esperar por ele bloqueia a requisição até 240 s.
     * Mesma condição do gate de boot do sidecar (debug = máquina de dev).
     */
    protected function aiRunnerEnvironmentMissing(string $role, string $engine): bool
    {
        if ($this->runtimeOf($role, $engine) !== 'ai_runner') {
            return false;
        }

        return config('app.debug') !== true
            && ! is_file(storage_path('app/env-profile.json'));
    }

    protected function managerFor(string $role, string $engine): LocalModelManager
    {
        return LocalModelManager::forEngine($role, $engine)
            ?? app(LocalModelManager::class);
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
}
