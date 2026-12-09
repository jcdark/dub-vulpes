<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Voice;
use App\Models\VoiceBinding;
use App\Services\Engines\EngineCredentials;
use App\Services\FishAudioApi;
use App\Services\HardwareStatus;
use App\Services\LocalModelManager;
use App\Services\LocalServerSupervisor;
use App\Services\SettingsRepository;
use App\Services\Sts\StsManager;
use App\Services\Tts\CloudTtsProvider;
use App\Services\Tts\TtsManager;
use App\Support\ComfyuiServer;
use App\Support\EnginePaths;
use App\Support\EnginesInstallStatus;
use App\Support\GpuPolicy;
use App\Support\HfToken;
use App\Support\MediaCodecs;
use App\Support\SettingKeys;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Configurações de engines de voz: credenciais de API por usuário
 * (banco, encrypted; a chave nunca é devolvida ao frontend — só origem +
 * máscara), engine padrão e importação de vozes do ElevenLabs.
 */
class EngineSettingsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $manager = app(TtsManager::class);
        $credentials = app(EngineCredentials::class);

        $engines = collect($manager->available($user))
            ->map(function (array $engine) use ($user, $manager, $credentials) {
                $engine['has_credentials'] = false;
                $engine['source'] = null;
                $engine['masked'] = null;

                if ($engine['kind'] === 'cloud' && $manager->has($engine['id'])) {
                    $engine['has_credentials'] = true;
                    $engine['source'] = $credentials->source($user, $engine['id']);
                    $engine['masked'] = $credentials->mask($credentials->resolve($user, $engine['id']));
                }

                return $engine;
            })
            ->values()
            ->all();

        return Inertia::render('Settings/Engines', [
            'engines' => $engines,
            'engineDefault' => app(SettingsRepository::class)->get($user, SettingKeys::DEFAULT_TTS_ENGINE)
                ?? (string) config('engines.defaults.tts', 'fish'),
            'stsEngines' => app(StsManager::class)->available($user),
            'stsDefault' => app(StsManager::class)->defaultEngine($user),
            // Categoria Sing (música — módulo de músicas): card YuE2 com
            // estado do ComfyUI/modelos + placa em uso
            'singEngines' => $this->singEngines(),
            'singDefault' => (string) config('engines.defaults.sing', 'yue2'),
            'generationStrategy' => app(SettingsRepository::class)->get($user, SettingKeys::GENERATION_STRATEGY)
                ?? (string) config('fishdub.generation_strategy', 'tts'),
            // Modelo de geração do Fish Audio (por usuário) + whitelist para
            // o seletor da aba Engines — setting com modelo que saiu do enum
            // (ex.: s2.1-pro-free) volta para o default
            'fishModel' => FishAudioApi::normalizeModel(
                app(SettingsRepository::class)->get($user, SettingKeys::FISH_MODEL),
            ),
            'fishModels' => config('fish.models', []),
            'uiLocale' => app(SettingsRepository::class)->get($user, SettingKeys::UI_LOCALE) ?? 'pt',
            'multimedia' => $this->multimediaSettings($user),
            'hardware' => $this->hardwareSettings(),
            'hfToken' => $this->hfTokenSettings(),
        ]);
    }

    /**
     * Estado do token do Hugging Face para a aba Sistema: ativo? qual a
     * origem (salvo no app / arquivo legado / variáveis de ambiente)? e a
     * máscara — o token inteiro nunca volta ao frontend.
     */
    private function hfTokenSettings(): array
    {
        $token = HfToken::resolve();

        return [
            'set' => $token !== '',
            'source' => HfToken::source(),
            'masked' => $token !== '' ? HfToken::mask($token) : null,
            'env_detected' => HfToken::fromEnvironment() !== '',
        ];
    }

    /**
     * Estado da política de GPU da máquina (placa principal + apoio) para a
     * aba Hardware: índice escolhido (null = automático) e as GPUs visíveis
     * (nome + VRAM via nvidia-smi, já com cache). O flag "supported" vem do
     * /healthz do runner (arquitetura no get_arch_list do torch); null =
     * runner fora do ar (não sabemos).
     */
    private function hardwareSettings(): array
    {
        $health = app(LocalModelManager::class)->health();
        $runnerGpus = collect($health['gpus'] ?? [])->keyBy('index');

        $gpus = collect(app(HardwareStatus::class)->snapshot()['gpus'] ?? [])
            ->values()
            ->map(fn (array $gpu, int $index) => $gpu + [
                'index' => $index,
                'supported' => $runnerGpus->get($index)['supported'] ?? null,
                'free_mb' => $runnerGpus->get($index)['free_mb'] ?? null,
            ])
            ->all();

        return [
            'primary_gpu' => GpuPolicy::primaryIndex(), // null = automático
            'runner_device' => $health['device'] ?? null,
            'gpus' => $gpus,
        ];
    }

    /**
     * Grava a GPU principal escolhida na aba Hardware (arquivo de máquina
     * gpu-policy.json). O Python relê o arquivo a cada carga de modelo —
     * sem reinício do runner. Validação manual (não $request->validate): o
     * select do front envia STRING ("0"/"1"/"auto") e o erro volta como
     * message_key para a UI traduzir no idioma corrente.
     */
    public function updateHardware(Request $request)
    {
        $gpuCount = count(app(HardwareStatus::class)->snapshot()['gpus'] ?? []);
        $allowed = array_merge(['auto'], $gpuCount > 0 ? array_map('strval', range(0, $gpuCount - 1)) : []);
        $value = $request->input('primary_gpu');

        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            return response()->json([
                'ok' => false,
                'message_key' => 'settings.hardware.invalid',
            ], 422);
        }

        if ($value === 'auto') {
            GpuPolicy::write(null, null);

            return response()->json([
                'ok' => true,
                'message_key' => 'settings.hardware.saved',
            ]);
        }

        // Resolve o NOME da placa escolhida: o Python casa pelo nome (a
        // ordem do nvidia-smi pode divergir do índice do torch)
        $name = null;
        foreach (app(HardwareStatus::class)->snapshot()['gpus'] ?? [] as $gpu) {
            if (($gpu['index'] ?? null) === (int) $value) {
                $name = $gpu['name'] ?? null;
                break;
            }
        }

        GpuPolicy::write((int) $value, $name);

        return response()->json([
            'ok' => true,
            'message_key' => 'settings.hardware.saved',
        ]);
    }

    /**
     * Preferências de Multimídia do usuário (codecs de vídeo/áudio) com os
     * padrões do sistema + disponibilidade de NVENC para os selects.
     */
    private function multimediaSettings($user): array
    {
        $repository = app(SettingsRepository::class);
        $keyMap = [
            'video_codec' => SettingKeys::VIDEO_CODEC,
            'video_container' => SettingKeys::VIDEO_CONTAINER,
            'video_quality' => SettingKeys::VIDEO_QUALITY,
            'audio_codec' => SettingKeys::AUDIO_CODEC,
            'audio_bitrate' => SettingKeys::AUDIO_BITRATE,
            'audio_sample_rate' => SettingKeys::AUDIO_SAMPLE_RATE,
            'audio_bit_depth' => SettingKeys::AUDIO_BIT_DEPTH,
        ];

        $values = [];
        foreach ($keyMap as $key => $settingKey) {
            $values[$key] = (string) $repository->get($user, $settingKey, MediaCodecs::DEFAULTS[$key]);
        }

        return $values + [
            'nvenc_available' => MediaCodecs::nvencAvailable(),
            'video_codecs' => MediaCodecs::videoCodecOptions(MediaCodecs::nvencAvailable()),
            'video_containers' => MediaCodecs::VIDEO_CONTAINERS,
            'audio_codecs' => collect(MediaCodecs::AUDIO_CODECS)->map(fn ($codec) => $codec['label'])->all(),
            'audio_bitrates' => MediaCodecs::AUDIO_BITRATES,
            'audio_sample_rates' => MediaCodecs::AUDIO_SAMPLE_RATES,
            'audio_bit_depths' => MediaCodecs::AUDIO_BIT_DEPTHS,
        ];
    }

    public function storeCredential(Request $request, string $engine)
    {
        $provider = $this->cloudProvider($engine);

        $validated = $request->validate([
            'api_key' => ['required', 'string', 'min:20', 'max:255'],
        ]);

        // Espaço/quebra colados junto com a chave fazem o API rejeitar (401)
        $apiKey = trim($validated['api_key']);

        $result = $provider->verifyKey($apiKey);
        if (! $result['ok']) {
            return response()->json([
                'ok' => false,
                'message' => $result['detail'] ?? 'Chave inválida.',
            ]);
        }

        app(SettingsRepository::class)->set($request->user(), $provider->credentialSettingKey(), $apiKey);

        $suffix = ! empty($result['label'])
            ? ' — plano '.$result['label'].(! empty($result['detail']) ? " ({$result['detail']})" : '')
            : '.';

        return response()->json([
            'ok' => true,
            'message' => 'Chave salva e validada'.$suffix.'.',
        ]);
    }

    public function destroyCredential(Request $request, string $engine)
    {
        $provider = $this->cloudProvider($engine);
        app(SettingsRepository::class)->set($request->user(), $provider->credentialSettingKey(), null);

        return response()->json([
            'ok' => true,
            'message' => 'Chave removida.',
        ]);
    }

    /**
     * Testa a chave configurada (própria ou global) e devolve JSON puro —
     * é uma ação ajax do botão "Testar", sem redirect/flash (evita o 302
     * que o Inertia seguia sem feedback visível).
     */
    public function testCredential(Request $request, string $engine)
    {
        $provider = $this->cloudProvider($engine);

        $key = app(EngineCredentials::class)->resolve($request->user(), $engine);
        abort_unless($key !== null, 422, 'Nenhuma chave configurada para esta engine.');

        $result = $provider->verifyKey($key);

        if ($result['ok']) {
            $message = 'Chave válida'
                .(! empty($result['label']) ? " — plano {$result['label']}" : '')
                .(! empty($result['detail']) ? " ({$result['detail']})" : '').'.';
        } else {
            $message = $result['detail'] ?? 'Chave inválida.';
        }

        return response()->json([
            'ok' => (bool) $result['ok'],
            'message' => $message,
        ]);
    }

    public function updateDefaults(Request $request)
    {
        $manager = app(TtsManager::class);

        $validated = $request->validate([
            'default_tts_engine' => [
                'nullable',
                'string',
                Rule::in(collect($manager->available())->pluck('id')->all()),
            ],
            'default_sts_engine' => [
                'nullable',
                'string',
                Rule::in(array_keys(config('engines.sts', []))),
            ],
            'generation_strategy' => ['nullable', 'string', Rule::in(['tts', 'tts_sts'])],
            'ui_locale' => ['nullable', 'string', Rule::in(['pt', 'en', 'es', 'fr', 'ch'])],
            // Multimídia: catálogo de codecs do sistema (NVENC filtrado sem GPU)
            'video_codec' => [
                'nullable',
                'string',
                Rule::in(array_keys(MediaCodecs::videoCodecOptions(MediaCodecs::nvencAvailable()))),
            ],
            'video_container' => ['nullable', 'string', Rule::in(array_keys(MediaCodecs::VIDEO_CONTAINERS))],
            'video_quality' => ['nullable', 'string', Rule::in(array_keys(MediaCodecs::VIDEO_QUALITIES))],
            'audio_codec' => ['nullable', 'string', Rule::in(array_keys(MediaCodecs::AUDIO_CODECS))],
            'audio_bitrate' => ['nullable', 'string', Rule::in(MediaCodecs::AUDIO_BITRATES)],
            'audio_sample_rate' => ['nullable', 'integer', Rule::in(MediaCodecs::AUDIO_SAMPLE_RATES)],
            'audio_bit_depth' => ['nullable', 'integer', Rule::in(MediaCodecs::AUDIO_BIT_DEPTHS)],
        ]);

        $repository = app(SettingsRepository::class);

        if (! empty($validated['default_tts_engine'])) {
            $repository->set($request->user(), SettingKeys::DEFAULT_TTS_ENGINE, $validated['default_tts_engine']);
        }
        if (! empty($validated['default_sts_engine'])) {
            $repository->set($request->user(), SettingKeys::DEFAULT_STS_ENGINE, $validated['default_sts_engine']);
        }
        if (! empty($validated['generation_strategy'])) {
            $repository->set($request->user(), SettingKeys::GENERATION_STRATEGY, $validated['generation_strategy']);
        }
        if (! empty($validated['ui_locale'])) {
            $repository->set($request->user(), SettingKeys::UI_LOCALE, $validated['ui_locale']);
        }

        $multimediaKeys = [
            'video_codec' => SettingKeys::VIDEO_CODEC,
            'video_container' => SettingKeys::VIDEO_CONTAINER,
            'video_quality' => SettingKeys::VIDEO_QUALITY,
            'audio_codec' => SettingKeys::AUDIO_CODEC,
            'audio_bitrate' => SettingKeys::AUDIO_BITRATE,
            'audio_sample_rate' => SettingKeys::AUDIO_SAMPLE_RATE,
            'audio_bit_depth' => SettingKeys::AUDIO_BIT_DEPTH,
        ];
        foreach ($multimediaKeys as $field => $settingKey) {
            if (! empty($validated[$field])) {
                $repository->set($request->user(), $settingKey, (string) $validated[$field]);
            }
        }

        return response()->json([
            'ok' => true,
            'message' => 'Preferências atualizadas.',
        ]);
    }

    /**
     * Salva o modelo de geração do Fish Audio escolhido na aba Engines. O
     * valor vai EXATAMENTE no header "model" da API — validação manual com
     * message_key (mesmo padrão do updateHardware: o erro volta traduzível
     * no idioma corrente da UI).
     */
    public function storeFishModel(Request $request)
    {
        $model = $request->input('model');
        $allowed = array_keys(config('fish.models', []));

        if (! is_string($model) || ! in_array($model, $allowed, true)) {
            return response()->json([
                'ok' => false,
                'message_key' => 'settings.fish_model.invalid',
            ], 422);
        }

        app(SettingsRepository::class)->set($request->user(), SettingKeys::FISH_MODEL, $model);

        return response()->json([
            'ok' => true,
            'message_key' => 'settings.fish_model.saved',
        ]);
    }

    public function importElevenLabsVoices(Request $request)
    {
        $provider = $this->cloudProvider('elevenlabs');
        $user = $request->user();

        abort_unless($provider->isConfigured($user), 422, 'Conecte o ElevenLabs antes de importar vozes.');

        $voices = $provider->listVoices($user);

        $imported = 0;
        foreach ($voices as $remote) {
            if ($remote['id'] === '') {
                continue;
            }

            $exists = VoiceBinding::query()
                ->where('provider', 'elevenlabs')
                ->where('provider_voice_id', $remote['id'])
                ->whereHas('voice', fn ($query) => $query->where('user_id', $user->id))
                ->exists();
            if ($exists) {
                continue;
            }

            $voice = Voice::create([
                'user_id' => $user->id,
                'name' => $remote['name'],
                'description' => $remote['description'],
            ]);

            $voice->bindings()->create([
                'provider' => 'elevenlabs',
                'provider_voice_id' => $remote['id'],
                'status' => 'ready',
                'metadata' => array_filter([
                    'category' => $remote['category'],
                    'preview_url' => $remote['preview_url'],
                ]),
            ]);

            $imported++;
        }

        return response()->json([
            'ok' => true,
            'message' => $imported.' de '.count($voices).' vozes importadas do ElevenLabs.',
            'imported' => $imported,
        ]);
    }

    protected function cloudProvider(string $engine): CloudTtsProvider
    {
        $manager = app(TtsManager::class);
        abort_unless($manager->has($engine), 404, 'Engine desconhecida.');

        try {
            $provider = $manager->engine($engine);
        } catch (InvalidArgumentException) {
            abort(404, 'Engine desconhecida.');
        }

        abort_unless($provider instanceof CloudTtsProvider, 422, 'Esta engine não usa chave de API.');

        return $provider;
    }

    /**
     * Salva o token do Hugging Face informado pelo usuário (modal da primeira
     * abertura do desktop e Configurações → Sistema) no banco (settings,
     * cifrado). Os spawns de Python leem dele via App\Support\HfToken — o
     * token salvo no app especializa (e prevalece sobre) o das variáveis de
     * ambiente da máquina.
     */
    public function storeHfToken(Request $request)
    {
        $token = trim((string) $request->input('token', ''));

        if (! preg_match('/^hf_[A-Za-z0-9]{20,}$/', $token)) {
            return response()->json([
                'ok' => false,
                'message_key' => 'dashboard.hf_token.invalid',
            ]);
        }

        app(SettingsRepository::class)->set($request->user(), SettingKeys::HF_TOKEN, $token);

        return response()->json([
            'ok' => true,
            'message_key' => 'dashboard.hf_token.saved',
            'hf' => [
                'set' => true,
                'source' => 'saved',
                'masked' => HfToken::mask($token),
                'env_detected' => HfToken::fromEnvironment() !== '',
            ],
        ]);
    }

    /**
     * Remove o token especializado salvo no banco — a resolução volta para o
     * arquivo legado da primeira abertura (se existir) ou para as variáveis
     * de ambiente da máquina.
     */
    public function destroyHfToken(Request $request)
    {
        app(SettingsRepository::class)->set($request->user(), SettingKeys::HF_TOKEN, null);

        $token = HfToken::resolve();

        return response()->json([
            'ok' => true,
            'message_key' => 'settings.hf.removed',
            'hf' => [
                'set' => $token !== '',
                'source' => HfToken::source(),
                'masked' => $token !== '' ? HfToken::mask($token) : null,
                'env_detected' => HfToken::fromEnvironment() !== '',
            ],
        ]);
    }

    /**
     * Dispara a instalação automática dos motores locais pendentes (Seed-VC,
     * Fish Speech V1/V2) — a tela de configurações chama ao abrir e mostra o
     * passo a passo pelo polling de enginesInstallStatus().
     */
    public function startEnginesInstall(Request $request)
    {
        $missing = $this->pendingEngineInstalls();

        if ($missing === []) {
            return response()->json(['status' => 'idle', 'missing' => [], 'engines' => []]);
        }

        $status = EnginesInstallStatus::read();

        // Já rodando (e status fresco — arquivo velho = processo morreu)
        $fresh = isset($status['updated_at'])
            && strtotime((string) $status['updated_at']) > time() - 1800;
        if (($status['status'] ?? null) === 'running' && $fresh) {
            return response()->json($status + ['missing' => $missing]);
        }

        $result = app(LocalServerSupervisor::class)->startEnginesInstall();

        return response()->json([
            'status' => $result === 'unavailable' ? 'blocked' : 'running',
            'missing' => $missing,
            'engines' => [],
        ]);
    }

    /** Progresso da instalação automática (passo a passo por motor). */
    public function enginesInstallStatus(Request $request)
    {
        return response()->json(EnginesInstallStatus::read());
    }

    /**
     * Motores com instalação MANUAL (auto_install=false): id → slot do
     * arquivo de status. O botão da tela dispara aqui — a instalação
     * automática do primeiro boot NUNCA baixa estes motores.
     *
     * @var array<string, string>
     */
    private const MANUAL_INSTALLS = [
        'fish_speech_v1' => 'fish_speech_v1',
        'drama3' => 'drama3',
        // Modelos do YuE2 (módulo de músicas): checkpoint 3B + encoder
        'yue2' => 'yue2',
    ];

    /** Janela de "instalação em andamento" por motor (downloads pesados). */
    private const MANUAL_INSTALL_WINDOWS = [
        'drama3' => 7200, // ~14 GB
        'yue2' => 7200,   // ~5 GB
    ];

    /**
     * Dispara a instalação MANUAL de um motor (botão em Configurações →
     * Engines): Fish Speech V1 (clone + venv + pesos S1-mini via install-all
     * --only), Drama-3 (binários audio.cpp + CUDA runtime + GGUF
     * drama3-small, ~14 GB) ou os modelos do YuE2 (checkpoint 3B + encoder).
     * Cada motor escreve o passo a passo no slot próprio — mesmo contrato
     * do status automático, mesmo modal na tela.
     */
    public function startManualInstall(Request $request)
    {
        $engine = (string) $request->input('engine');
        abort_unless(array_key_exists($engine, self::MANUAL_INSTALLS), 404);

        // enabled/auto_install vivem na config da categoria (tts ou sing)
        $config = config("engines.tts.{$engine}") ?? config("engines.sing.{$engine}");
        abort_unless(is_array($config), 404);
        abort_unless(($config['enabled'] ?? true) === true, 404);
        abort_unless(($config['auto_install'] ?? true) === false, 422);

        $slot = self::MANUAL_INSTALLS[$engine];
        $status = EnginesInstallStatus::read($slot);

        // Já rodando (janela generosa: os GGUF/checkpoints baixam por horas —
        // arquivo velho além disso = processo morreu)
        $freshWindow = self::MANUAL_INSTALL_WINDOWS[$engine] ?? 3600;
        $fresh = isset($status['updated_at'])
            && strtotime((string) $status['updated_at']) > time() - $freshWindow;
        if (($status['status'] ?? null) === 'running' && $fresh) {
            return response()->json($status);
        }

        $result = match ($engine) {
            'drama3' => app(LocalServerSupervisor::class)->startDrama3Install(),
            'yue2' => app(LocalServerSupervisor::class)->startYue2Install(),
            default => app(LocalServerSupervisor::class)->startFishSpeechInstall(
                str_starts_with($engine, 'fish_speech_v') ? substr($engine, -2) : '',
            ),
        };

        return response()->json([
            'status' => $result === 'unavailable' ? 'blocked' : 'running',
            'engines' => [],
        ]);
    }

    /** Progresso da instalação manual de um motor (slot próprio). */
    public function manualInstallStatus(Request $request)
    {
        $engine = (string) $request->query('engine');
        abort_unless(array_key_exists($engine, self::MANUAL_INSTALLS), 404);

        return response()->json(EnginesInstallStatus::read(self::MANUAL_INSTALLS[$engine]));
    }

    /** Estado do ComfyUI do módulo de músicas (card YuE2 na aba Engines). */
    public function comfyuiStatus()
    {
        $state = ComfyuiServer::read();

        return response()->json([
            'present' => EnginePaths::comfyUiPresent(),
            'models_installed' => EnginePaths::comfyUiModelsInstalled(),
            'server' => $state,
        ]);
    }

    /** Categoria Sing (música): engines disponíveis + estado do ComfyUI. */
    private function singEngines(): array
    {
        $server = ComfyuiServer::read();

        $engines = [];
        foreach (config('engines.sing', []) as $id => $config) {
            if (($config['enabled'] ?? true) === false) {
                continue;
            }

            $engines[] = [
                'id' => (string) $id,
                'label' => (string) ($config['label'] ?? $id),
                'kind' => (string) ($config['kind'] ?? 'local'),
                'auto_install' => $config['auto_install'] ?? true,
                'installed' => EnginePaths::comfyUiInstalled(),
                'comfyui_present' => EnginePaths::comfyUiPresent(),
                'server' => $server,
            ];
        }

        return $engines;
    }

    /** @return array<int, string> ids de motores/instalações pendentes */
    private function pendingEngineInstalls(): array
    {
        $checks = [
            'seed_vc' => ['engines.sts', fn () => ! EnginePaths::seedVcInstalled()],
            'omnivoice' => ['engines.tts', fn () => ! EnginePaths::omnivoiceInstalled()],
            'fish_speech_v1' => ['engines.tts', fn () => ! EnginePaths::fishSpeechInstalled('v1')],
            'fish_speech_v2' => ['engines.tts', fn () => ! EnginePaths::fishSpeechInstalled('v2')],
        ];

        $missing = [];
        foreach ($checks as $id => [$base, $absent]) {
            // enabled=false oculta a engine (pendente de desenvolvimento);
            // auto_install=false é instalação MANUAL (drama3) — nunca entra
            // no fish:engines:install-all disparado na abertura da tela
            if (config("{$base}.{$id}.enabled", true) === false
                || config("{$base}.{$id}.auto_install", true) === false) {
                continue;
            }
            if ($absent()) {
                $missing[] = $id;
            }
        }

        return $missing;
    }
}
