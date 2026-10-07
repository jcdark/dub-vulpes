<?php

namespace App\Http\Controllers;

use App\Jobs\BootDedicatedServer;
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
        // o runner morre no import (fastapi ausente) e esperar por ele
        // bloqueia a requisição por até 240 s (ou fatal de 30 s no
        // max_execution_time velho) — "Server Error" no card de Motores.
        // Falha rápida com mensagem honesta; dev/env-profile seguem normal.
        if ($this->aiRunnerEnvironmentMissing($role, $engine)) {
            return response()->json([
                'ok' => false,
                'error' => self::AI_ENVIRONMENT_MESSAGE,
                'message' => self::AI_ENVIRONMENT_MESSAGE,
            ], 503);
        }

        try {
            // Regra de residência (1 TTS + 1 STS): o modelo novo expulsa os
            // demais do mesmo papel — sem tocar nas engines do outro papel.
            // Boot wait curto: serviço não saudável dispara o início em
            // segundo plano e a request responde na hora — esperar o boot
            // completo aqui (240–900 s) estoura o max_execution_time do
            // Apache na web (120 s) e congela a UI no desktop.
            app(EngineResidency::class)->enforceSingle($role, $engine);
            $manager = $this->managerFor($role, $engine);
            $manager->load($engine, $role, self::HTTP_BOOT_WAIT_SECONDS);
        } catch (RunnerUnavailableException $e) {
            return response()->json([
                'ok' => false,
                'error' => self::SERVICE_STARTING_MESSAGE,
                'message' => self::SERVICE_STARTING_MESSAGE,
                'detail' => $e->getMessage(),
            ], 503);
        }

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

        if ($version === null) {
            return $this->allStatus();
        }

        // Engine desabilitada (enabled=false, ex.: pendente de desenvolvimento)
        // não sobe o servidor dedicado pela UI
        if (config("engines.tts.{$engine}.enabled", true) === false) {
            return $this->allStatus();
        }

        // Saúde tem cache de 30s: invalida para o probe refletir o boot novo
        Cache::forget('fishdub.health.fishspeech.'.$version);

        $status = $this->allStatus();

        if (($status[$engine]['status'] ?? null) === 'ready') {
            return $status;
        }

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
     * tts_sts — o usuário já optou por STS, então subir/carregar aqui é uso
     * legítimo (diferente do status passivo). Idempotente: se já residente,
     * o load é no-op no servidor.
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

        try {
            // Regra de residência: este STS fica como o único do papel
            // (boot wait curto — ver switch())
            app(EngineResidency::class)->enforceSingle('sts', $engine);
            $this->managerFor('sts', $engine)->load($engine, 'sts', self::HTTP_BOOT_WAIT_SECONDS);
        } catch (RunnerUnavailableException $e) {
            return response()->json([
                'ok' => false,
                'engine' => $engine,
                'error' => self::SERVICE_STARTING_MESSAGE,
                'message' => self::SERVICE_STARTING_MESSAGE,
                'detail' => $e->getMessage(),
            ], 503);
        }

        return response()->json(['ok' => true, 'engine' => $engine]);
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

    /** Espera máxima pelo boot do serviço local em endpoints HTTP
     * interativos (switch/preload): o spawn continua em segundo plano. */
    protected const HTTP_BOOT_WAIT_SECONDS = 15;

    /** Mensagem quando o serviço não ficou saudável dentro da espera curta:
     * ele SEGUE subindo em segundo plano (spawn persiste além da request). */
    protected const SERVICE_STARTING_MESSAGE =
        'Serviço local iniciando em segundo plano — aguarde o indicador do motor ficar pronto (pode levar até 1 min) e clique em Carregar novamente.';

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
        if ($this->runtimeOf($role, $engine) === 'seedvc') {
            return $this->seedvcManager();
        }

        if ($this->runtimeOf($role, $engine) === 'omnivoice') {
            return $this->omnivoiceManager();
        }

        return app(LocalModelManager::class);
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
