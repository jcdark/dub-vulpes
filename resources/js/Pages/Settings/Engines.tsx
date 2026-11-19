import AppLayout from '@/Layouts/AppLayout';
import HardwareSection from '@/Components/Settings/HardwareSection';
import InstallStepsModal from '@/Components/Settings/InstallStepsModal';
import ModelLoadControls from '@/Components/Settings/ModelLoadControls';
import MultimediaSection, {type MediaKey} from '@/Components/Settings/MultimediaSection';
import type {
    EngineCard,
    HardwareSettings,
    InstallStatusPayload,
    LocalStatusEntry,
    MultimediaSettings,
    StsEngine,
} from '@/Components/Settings/settingsEnginesTypes';
import {Head, router} from '@inertiajs/react';
import {CircuitBoard, Cloud, Cpu, Film, HardDrive, KeyRound, Loader2, Music, PackageOpen, RefreshCw, Settings2, Trash2} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import axios from 'axios';

/** Estado do token do Hugging Face (backend: EngineSettingsController::hfTokenSettings). */
interface HfTokenInfo {
    set: boolean;
    source: 'saved' | 'file' | 'environment' | null;
    masked: string | null;
    env_detected: boolean;
}

interface Props {
    engines: EngineCard[];
    engineDefault: string;
    stsEngines?: StsEngine[];
    stsDefault?: string;
    // Categoria Sing (música — módulo de músicas): card YuE2 + estado do
    // ComfyUI (placa em uso incluída)
    singEngines?: SingEngine[];
    singDefault?: string;
    generationStrategy?: string;
    uiLocale?: string;
    multimedia?: MultimediaSettings;
    hardware?: HardwareSettings;
    hfToken?: HfTokenInfo;
    fishModel?: string;
    fishModels?: Record<string, string>;
}

/** Engine da categoria Sing (config('engines.sing') + estado do ComfyUI). */
export interface SingEngine {
    id: string;
    label: string;
    kind: string;
    auto_install: boolean;
    installed: boolean;
    comfyui_present: boolean;
    server: {port: number; device: number | null; device_name: string | null; updated_at: string | null} | null;
}

const KEY_URLS: Record<string, string> = {
    fish: 'https://fish.audio/dashboard',
    elevenlabs: 'https://elevenlabs.io/app/settings/api-keys',
};

// Instalação dos motores que vivem fora da venv principal (engines/) —
// necessária apenas uma vez; o dia a dia sobe os serviços sozinho
const INSTALL_COMMANDS: Record<string, string> = {
    fish_speech_v1: 'php artisan fish:engines --install=fish-speech --weights=v1',
    fish_speech_v2: 'php artisan fish:engines --install=fish-speech --weights=v2',
    seed_vc: 'php artisan fish:engines --install=seed-vc',
    omnivoice: 'php artisan fish:engines --install=omnivoice',
};

// Nota de licença/requisito específica por motor local — textos definidos
// dentro do componente (dependem do idioma corrente)
const LOCAL_NOTE_KEYS: Record<string, string> = {
    fish_speech_v1: 'settings.notes.fish_speech_v1',
    fish_speech_v2: 'settings.notes.fish_speech_v2',
    seed_vc: 'settings.notes.seed_vc',
    chatterbox: 'settings.notes.chatterbox',
    chatterbox_vc: 'settings.notes.chatterbox_vc',
    omnivoice: 'settings.notes.omnivoice',
};

export default function Engines({
    engines,
    engineDefault,
    stsEngines = [],
    stsDefault = 'chatterbox_vc',
    singEngines = [],
    singDefault = 'yue2',
    generationStrategy = 'tts',
    uiLocale = 'pt',
    multimedia,
    hardware,
    hfToken = {set: false, source: null, masked: null, env_detected: false},
    fishModel = 's2.1-pro',
    fishModels = {},
}: Props) {
    const {t} = useTranslation();
    const [apiKeys, setApiKeys] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<string | null>(null);
    const [defaultEngine, setDefaultEngine] = useState(engineDefault);
    const [stsEngine, setStsEngine] = useState(stsDefault);
    const [strategy, setStrategy] = useState(generationStrategy);
    const [selectedLocale, setSelectedLocale] = useState(uiLocale);
    const [localStatus, setLocalStatus] = useState<Record<string, LocalStatusEntry>>({});
    const [install, setInstall] = useState<InstallStatusPayload | null>(null);
    const installStartedRef = useRef(false);
    // Instalação MANUAL de um motor (auto_install=false — Fish Speech V1,
    // Drama-3): mesmo modal de passos, status em slot próprio por motor
    const [manualInstall, setManualInstall] = useState<{engine: string; payload: InstallStatusPayload} | null>(null);
    const [actionResults, setActionResults] = useState<Record<string, {ok: boolean; message: string}>>({});
    // O texto NÃO é capturado com t() na ação (congelaria o idioma do
    // momento — ex.: "Preferências atualizadas." após trocar o idioma):
    // guarda a chave i18n e resolve no render com o idioma corrente
    const [defaultsMessage, setDefaultsMessage] = useState<{ok: boolean; messageKey: string} | null>(null);
    const [defaultsError, setDefaultsError] = useState<string | null>(null);
    const [section, setSection] = useState<'system' | 'models' | 'multimedia' | 'hardware'>('models');
    // Token do Hugging Face (aba Sistema): estado espelha o backend; o token
    // inteiro nunca chega ao frontend (só origem + máscara)
    const [hf, setHf] = useState<HfTokenInfo>(hfToken);
    const [hfInput, setHfInput] = useState('');
    const [hfBusy, setHfBusy] = useState(false);
    const [hfMessage, setHfMessage] = useState<{ok: boolean; messageKey: string} | null>(null);
    // Modelo de geração do Fish Audio (Configurações → Engines): setting por
    // usuário; mensagem vai de message_key para resolver no idioma corrente
    const [selectedFishModel, setSelectedFishModel] = useState(fishModel);
    const [fishMessage, setFishMessage] = useState<{ok: boolean; messageKey: string} | null>(null);
    const [media, setMedia] = useState({
        video_codec: multimedia?.video_codec ?? 'x264',
        video_container: multimedia?.video_container ?? 'mp4',
        video_quality: multimedia?.video_quality ?? 'normal',
        audio_codec: multimedia?.audio_codec ?? 'flac',
        audio_bitrate: multimedia?.audio_bitrate ?? '192k',
        audio_sample_rate: multimedia?.audio_sample_rate ?? 48000,
        audio_bit_depth: multimedia?.audio_bit_depth ?? 16,
    });

    const hasLocalEngines = engines.some((engine) => engine.kind === 'local');
    const anyLoading = Object.values(localStatus).some((entry) => entry?.status === 'loading');

    const localNotes: Record<string, string> = {
        fish_speech_v1: t('settings.notes.fish_speech_v1'),
        fish_speech_v2: t('settings.notes.fish_speech_v2'),
        seed_vc: t('settings.notes.seed_vc'),
        chatterbox: t('settings.notes.chatterbox'),
        chatterbox_vc: t('settings.notes.chatterbox_vc'),
        omnivoice: t('settings.notes.omnivoice'),
        drama3: t('settings.notes.drama3'),
        yue2: t('settings.notes.yue2'),
    };

    // Estado do ComfyUI (categoria Sing): atualizado da página + polling
    // leve enquanto houver instalação em andamento
    const [comfyui, setComfyui] = useState<SingEngine['server'] | null>(singEngines[0]?.server ?? null);
    useEffect(() => {
        if (singEngines.length === 0) return;
        const load = () =>
            axios
                .get(route('settings.engines.comfyui.status'))
                .then(({data}) => setComfyui(data.server ?? null))
                .catch(() => {});
        void load();
        const timer = window.setInterval(load, 8000);
        return () => window.clearInterval(timer);
    }, [singEngines.length, manualInstall?.engine]);

    /** Texto de estado no idioma corrente: usa a chave i18n do backend quando existir. */
    const statusMessage = (entry?: LocalStatusEntry): string | null => {
        if (!entry) return null;
        if (entry.message_key) {
            return t(entry.message_key, entry.message_params ?? {});
        }

        return entry.message ?? null;
    };

    /** Erro de estado no idioma corrente (ex.: motor não instalado). */
    const statusError = (entry?: LocalStatusEntry): string | null => {
        if (!entry) return null;

        return entry.error_key ? t(entry.error_key) : (entry.error ?? null);
    };

    // Status dos motores locais (ai-runner + Fish Speech + Seed-VC): sonda no
    // mount e enquanto houver carga em andamento — inclui as cargas iniciadas
    // pelos botões Carregar/Ejetar desta tela.
    useEffect(() => {
        if (!hasLocalEngines) return;

        let active = true;
        const load = () =>
            axios
                .get(route('models.status'))
                .then(({data}) => {
                    if (active) setLocalStatus(data ?? {});
                })
                .catch(() => {});

        void load();

        if (!anyLoading) {
            return () => {
                active = false;
            };
        }

        const timer = window.setInterval(load, 4000);

        return () => {
            active = false;
            window.clearInterval(timer);
        };
    }, [hasLocalEngines, anyLoading]);

    // Instalação automática: ao abrir a tela com motores locais pendentes
    // (Seed-VC / OmniVoice — os manuais S1-mini/Drama-3 NÃO entram), dispara
    // a instalação em segundo plano — a partir daí só acompanha o passo a
    // passo pelo polling do status
    const localInstallMissing = [
        ...engines.filter((engine) => engine.kind === 'local' && !engine.configured),
        ...stsEngines.filter((engine) => engine.kind === 'local' && !engine.configured),
    ].some((engine) => ['seed_vc', 'omnivoice'].includes(engine.id));

    useEffect(() => {
        if (!hasLocalEngines || installStartedRef.current) return;

        installStartedRef.current = true;
        axios
            .post(route('settings.engines.install.start'), {})
            .then(({data}) => {
                const payload = data as InstallStatusPayload;
                if (payload.status === 'running') {
                    setInstall(payload);
                }
            })
            .catch(() => {});
    }, [hasLocalEngines, localInstallMissing]);

    // Polling do passo a passo enquanto instala
    useEffect(() => {
        if (install?.status !== 'running') return;

        const timer = window.setInterval(() => {
            axios
                .get(route('settings.engines.install.status'))
                .then(({data}) => {
                    const payload = data as InstallStatusPayload;
                    if (payload.status !== 'running') {
                        window.clearInterval(timer);
                    }
                    setInstall((current) => (current ? payload : current));
                })
                .catch(() => {});
        }, 3000);

        return () => window.clearInterval(timer);
    }, [install?.status]);

    // Instalação MANUAL de um motor (botão do card): dispara e acompanha o
    // passo a passo no mesmo modal — status em slot próprio por motor
    const installManual = (engineId: string) => {
        setManualInstall({engine: engineId, payload: {status: 'running', engines: []}});
        axios
            .post(route('settings.engines.manual-install.start'), {engine: engineId})
            .then(({data}) => {
                const payload = data as InstallStatusPayload;
                if (payload.status === 'running') {
                    setManualInstall({engine: engineId, payload});
                } else {
                    setManualInstall(null);
                    setActionResults((prev) => ({
                        ...prev,
                        [engineId]: {ok: false, message: t('settings.manual_install.blocked')},
                    }));
                }
            })
            .catch(() => {
                setManualInstall(null);
                setActionResults((prev) => ({
                    ...prev,
                    [engineId]: {ok: false, message: t('settings.operation_failed')},
                }));
            });
    };

    // Polling do passo a passo da instalação manual enquanto roda
    useEffect(() => {
        if (manualInstall?.payload.status !== 'running') return;

        const engine = manualInstall.engine;
        const timer = window.setInterval(() => {
            axios
                .get(route('settings.engines.manual-install.status'), {params: {engine}})
                .then(({data}) => {
                    const payload = data as InstallStatusPayload;
                    if (payload.status !== 'running') {
                        window.clearInterval(timer);
                    }
                    setManualInstall((current) => (current && current.engine === engine ? {engine, payload} : current));
                })
                .catch(() => {});
        }, 3000);

        return () => window.clearInterval(timer);
    }, [manualInstall?.payload.status, manualInstall?.engine]);

    const setApiKey = (engine: string, value: string) =>
        setApiKeys((prev) => ({...prev, [engine]: value}));

    // Todas as ações desta página são ajax → JSON com resultado inline
    // (sem redirect 302/flash): o fim da chamada limpa o spinner
    const run = async (key: string, fn: () => Promise<unknown>) => {
        setBusy(key);
        try {
            await fn();
        } finally {
            setBusy(null);
        }
    };

    /** Extrai {ok, message} de uma resposta axios (sucesso, erro ou validação 422). */
    const toResult = (error: unknown): {ok: boolean; message: string} => {
        const response = (error as {response?: {data?: unknown}})?.response?.data;

        if (response && typeof response === 'object') {
            const data = response as {message?: unknown; errors?: Record<string, string[]>};

            return {
                ok: false,
                message: String(data.errors?.api_key?.[0] ?? data.message ?? t('settings.operation_failed')),
            };
        }

        return {ok: false, message: t('settings.operation_failed')};
    };

    const saveCredential = (engine: EngineCard) => {
        const value = (apiKeys[engine.id] ?? '').trim();
        if (value.length < 20) return;

        run(`save-${engine.id}`, async () => {
            try {
                const {data} = await axios.post(
                    route('settings.engines.credentials.store', {engine: engine.id}),
                    {api_key: value},
                );
                setActionResults((prev) => ({...prev, [engine.id]: {ok: Boolean(data.ok), message: String(data.message ?? '')}}));
                if (data.ok) {
                    setApiKey(engine.id, '');
                    // atualiza origem/máscara da chave nos props da página
                    router.reload({preserveScroll: true});
                }
            } catch (error) {
                setActionResults((prev) => ({...prev, [engine.id]: toResult(error)}));
            }
        });
    };

    const removeCredential = (engine: EngineCard) => {
        run(`remove-${engine.id}`, async () => {
            try {
                const {data} = await axios.delete(route('settings.engines.credentials.destroy', {engine: engine.id}));
                setActionResults((prev) => ({...prev, [engine.id]: {ok: Boolean(data.ok), message: String(data.message ?? '')}}));
                router.reload({preserveScroll: true});
            } catch (error) {
                setActionResults((prev) => ({...prev, [engine.id]: toResult(error)}));
            }
        });
    };

    const testCredential = (engine: EngineCard) => {
        run(`test-${engine.id}`, async () => {
            try {
                const {data} = await axios.post(route('settings.engines.test', {engine: engine.id}));
                setActionResults((prev) => ({
                    ...prev,
                    [engine.id]: {ok: Boolean(data.ok), message: String(data.message ?? '')},
                }));
            } catch (error) {
                setActionResults((prev) => ({...prev, [engine.id]: toResult(error)}));
            }
        });
    };

    const importVoices = (engine: EngineCard) => {
        run(`import-${engine.id}`, async () => {
            try {
                const {data} = await axios.post(route('settings.engines.elevenlabs.import'), {});
                setActionResults((prev) => ({
                    ...prev,
                    [engine.id]: {ok: Boolean(data.ok), message: String(data.message ?? '')},
                }));
            } catch (error) {
                setActionResults((prev) => ({...prev, [engine.id]: toResult(error)}));
            }
        });
    };

    const patchDefaults = async (payload: Record<string, string>) => {
        try {
            await axios.patch(route('settings.engines.defaults'), payload);
            setDefaultsMessage({ok: true, messageKey: 'settings.preferences_updated'});
            setDefaultsError(null);
        } catch (error) {
            setDefaultsMessage({ok: false, messageKey: ''});
            setDefaultsError(toResult(error).message);
        }
    };

    /** Texto do feedback das preferências no idioma corrente. */
    const defaultsMessageText = defaultsMessage
        ? (defaultsMessage.ok ? t(defaultsMessage.messageKey) : (defaultsError ?? t('settings.operation_failed')))
        : null;

    const saveDefault = (value: string) => {
        setDefaultEngine(value);
        setDefaultsMessage(null);
        void patchDefaults({default_tts_engine: value});
    };

    const saveStsEngine = (value: string) => {
        setStsEngine(value);
        setDefaultsMessage(null);
        void patchDefaults({default_sts_engine: value});
    };

    const saveStrategy = (value: string) => {
        setStrategy(value);
        setDefaultsMessage(null);
        void patchDefaults({generation_strategy: value});
    };

    const saveLocale = (value: string) => {
        setSelectedLocale(value);
        setDefaultsMessage(null);
        void patchDefaults({ui_locale: value}).then(() => {
            // O idioma é compartilhada via Inertia (HandleInertiaRequests):
            // recarrega para toda a UI re-renderizar no idioma escolhido
            router.reload();
        });
    };

    const saveFishModel = (value: string) => {
        setSelectedFishModel(value);
        setFishMessage(null);
        axios
            .post(route('settings.engines.fish-model.store'), {model: value})
            .then(({data}) => setFishMessage({ok: !!data.ok, messageKey: data.message_key ?? 'settings.fish_model.saved'}))
            .catch(() => setFishMessage({ok: false, messageKey: 'settings.fish_model.invalid'}));
    };

    // Token do Hugging Face: salva (banco, cifrado) ou remove o token
    // especializado do app — o backend devolve o novo estado (origem+máscara)
    const saveHfToken = async () => {
        setHfBusy(true);
        setHfMessage(null);
        try {
            const {data} = await axios.post(route('settings.hf-token.store'), {token: hfInput.trim()});
            if (data.ok) {
                if (data.hf) setHf(data.hf);
                setHfInput('');
                setHfMessage({ok: true, messageKey: 'settings.hf.saved'});
            } else {
                setHfMessage({ok: false, messageKey: data.message_key ?? 'settings.operation_failed'});
            }
        } catch {
            setHfMessage({ok: false, messageKey: 'settings.operation_failed'});
        } finally {
            setHfBusy(false);
        }
    };

    const removeHfToken = async () => {
        setHfBusy(true);
        setHfMessage(null);
        try {
            const {data} = await axios.delete(route('settings.hf-token.destroy'));
            if (data.ok && data.hf) setHf(data.hf);
            setHfMessage({ok: true, messageKey: data.message_key ?? 'settings.hf.removed'});
        } catch {
            setHfMessage({ok: false, messageKey: 'settings.operation_failed'});
        } finally {
            setHfBusy(false);
        }
    };

    // Multimídia: cada select salva o próprio campo nas preferências
    const saveMedia = (key: MediaKey, value: string | number) => {
        setMedia((prev) => ({...prev, [key]: value}));
        setDefaultsMessage(null);
        void patchDefaults({[key]: value});
    };

    // Carga/ejeção manual do modelo pelo registry (POST /models/switch e
    // /models/eject — ambos devolvem allStatus para atualizar os cartões)
    const loadModel = (engine: {id: string}, role: 'tts' | 'sts') => {
        run(`model-${engine.id}`, async () => {
            try {
                const {data} = await axios.post(route('models.switch'), {role, engine: engine.id});
                setLocalStatus((prev) => ({...prev, ...data}));
                setActionResults((prev) => ({
                    ...prev,
                    [`model-${engine.id}`]: {ok: true, message: t('settings.model_load_started')},
                }));
            } catch (error) {
                setActionResults((prev) => ({...prev, [`model-${engine.id}`]: toResult(error)}));
            }
        });
    };

    const ejectModel = (engine: {id: string}) => {
        run(`model-${engine.id}`, async () => {
            try {
                const {data} = await axios.post(route('models.eject'), {engine: engine.id});
                setLocalStatus((prev) => ({...prev, ...data}));
                setActionResults((prev) => ({
                    ...prev,
                    [`model-${engine.id}`]: {ok: true, message: t('settings.model_ejected')},
                }));
            } catch (error) {
                setActionResults((prev) => ({...prev, [`model-${engine.id}`]: toResult(error)}));
            }
        });
    };

    const statusText = (engine: {id?: string; kind: string; source?: string | null; masked?: string | null}): {label: string; tone: string} => {
        if (engine.kind === 'local') {
            const entry = engine.id ? localStatus[engine.id] : undefined;
            if (entry?.status === 'ready') {
                return {label: t('settings.status.server_active'), tone: 'text-emerald-400'};
            }
            if (entry?.status === 'loading') {
                return {label: t('settings.status.loading'), tone: 'text-amber-400'};
            }
            if (entry?.status === 'down') {
                return {label: t('settings.status.down'), tone: 'text-amber-400'};
            }
            if (entry?.status === 'error') {
                return {label: t('settings.status.unavailable'), tone: 'text-red-400'};
            }
            return {label: t('settings.status.checking'), tone: 'text-gray-500'};
        }
        if (engine.source === 'user') {
            return {label: t('settings.status.user_key', {masked: engine.masked}), tone: 'text-emerald-400'};
        }
        if (engine.source === 'global') {
            return {label: t('settings.status.global_key', {masked: engine.masked}), tone: 'text-sky-400'};
        }
        return {label: t('settings.status.not_configured'), tone: 'text-amber-400'};
    };

    return (
            <AppLayout title={t('settings.page_title')}>
            <Head title={t('settings.page_title')}/>
            <div className="mx-auto max-w-5xl">
                <div className="flex flex-col gap-6 md:flex-row">
                {/* Menu lateral de categorias */}
                <nav className="flex shrink-0 gap-2 md:w-56 md:flex-col">
                    {([
                        {id: 'system', label: t('settings.menu.system'), Icon: Settings2},
                        {id: 'models', label: t('settings.menu.models'), Icon: Cpu},
                        {id: 'multimedia', label: t('settings.menu.multimedia'), Icon: Film},
                        {id: 'hardware', label: t('settings.menu.hardware'), Icon: CircuitBoard},
                    ] as const).map(({id, label, Icon}) => (
                        <button
                            key={id}
                            type="button"
                            onClick={() => setSection(id)}
                            className={`flex items-center gap-2 rounded-lg px-3 py-2 text-sm transition md:w-full ${
                                section === id
                                    ? 'bg-sky-500/15 font-semibold text-sky-300'
                                    : 'text-gray-400 hover:bg-white/5 hover:text-white'
                            }`}
                        >
                            <Icon size={16} className="shrink-0"/>
                            {label}
                        </button>
                    ))}
                </nav>

                <div className="min-w-0 flex-1 space-y-6">
                {section === 'system' ? (
                    <>
                    <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                        <h2 className="text-base font-semibold text-white">{t('settings.locale.title')}</h2>
                        <p className="mt-1 text-sm text-gray-500">
                            {t('settings.locale.description')}
                        </p>
                        <select
                            value={selectedLocale}
                            onChange={(e) => saveLocale(e.target.value)}
                            className="mt-3 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        >
                            <option value="pt">{t('settings.locale.option_pt')}</option>
                            <option value="en">{t('settings.locale.option_en')}</option>
                            <option value="es">{t('settings.locale.option_es')}</option>
                            <option value="fr">{t('settings.locale.option_fr')}</option>
                            <option value="ch">{t('settings.locale.option_ch')}</option>
                        </select>

                        {defaultsMessage && (
                            <p className={`mt-4 text-sm ${defaultsMessage.ok ? 'text-emerald-400' : 'text-red-400'}`}>
                                {defaultsMessageText}
                            </p>
                        )}
                    </section>

                    <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-white">
                            <KeyRound size={18} className="text-sky-400"/>
                            {t('settings.hf.title')}
                        </h2>
                        <p className="mt-1 text-sm text-gray-500">{t('dashboard.hf_token.description')}</p>
                        <ol className="mt-3 list-decimal space-y-1 ps-5 text-sm text-gray-400">
                            <li>
                                {t('dashboard.hf_token.step_open')}{' '}
                                <a
                                    href="https://huggingface.co/settings/tokens"
                                    target="_blank"
                                    rel="noreferrer"
                                    className="text-sky-400 underline hover:text-sky-300"
                                >
                                    huggingface.co/settings/tokens
                                </a>
                            </li>
                            <li>{t('dashboard.hf_token.step_create')}</li>
                            <li>{t('dashboard.hf_token.step_paste')}</li>
                        </ol>

                        <p className="mt-3 text-sm">
                            {hf.set ? (
                                <span className="text-emerald-400">
                                    {t('settings.hf.state_set', {
                                        source: t(`settings.hf.source_${hf.source ?? 'environment'}`),
                                        masked: hf.masked ?? '',
                                    })}
                                </span>
                            ) : (
                                <span className="text-gray-500">{t('settings.hf.state_unset')}</span>
                            )}
                        </p>
                        {hf.env_detected && (
                            <p className="mt-1 text-xs text-gray-500">{t('settings.hf.env_note')}</p>
                        )}

                        <div className="mt-3 flex flex-wrap items-center gap-2">
                            <input
                                type="text"
                                value={hfInput}
                                onChange={(e) => setHfInput(e.target.value)}
                                placeholder="hf_xxxxxxxxxxxxxxxxxxxx"
                                className="min-w-[280px] flex-1 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                            />
                            <button
                                type="button"
                                onClick={saveHfToken}
                                disabled={hfBusy || hfInput.trim().length === 0}
                                className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                            >
                                {hfBusy ? <Loader2 size={14} className="animate-spin"/> : <KeyRound size={14}/>}
                                {t('settings.hf.save')}
                            </button>
                            {hf.source === 'saved' && (
                                <button
                                    type="button"
                                    onClick={removeHfToken}
                                    disabled={hfBusy}
                                    className="inline-flex items-center gap-2 rounded-md border border-red-500/30 px-4 py-2 text-sm text-red-300 transition hover:bg-red-500/10 disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    <Trash2 size={14}/>
                                    {t('settings.hf.remove')}
                                </button>
                            )}
                        </div>
                        {hfMessage && (
                            <div
                                className={`mt-3 rounded-lg border px-3 py-2 text-sm ${
                                    hfMessage.ok
                                        ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                                        : 'border-red-500/30 bg-red-500/10 text-red-300'
                                }`}
                            >
                                {t(hfMessage.messageKey)}
                            </div>
                        )}
                    </section>
                    </>
                ) : section === 'multimedia' ? (
                    <MultimediaSection
                        media={media}
                        multimedia={multimedia}
                        onSave={saveMedia}
                        message={defaultsMessage}
                        messageText={defaultsMessageText}
                    />
                ) : section === 'hardware' && hardware ? (
                    <HardwareSection hardware={hardware}/>
                ) : (
                <>
                <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                    <h2 className="text-base font-semibold text-white">{t('settings.defaults.title')}</h2>
                    <p className="mt-1 text-sm text-gray-500">
                        {t('settings.defaults.description')}
                    </p>
                    <select
                        value={defaultEngine}
                        onChange={(e) => saveDefault(e.target.value)}
                        className="mt-3 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                    >
                        {engines.map((engine) => (
                            <option key={engine.id} value={engine.id}>
                                {engine.label} ({engine.kind === 'local' ? t('settings.kind_local') : t('settings.kind_cloud')})
                            </option>
                        ))}
                    </select>

                    <h2 className="mt-6 text-base font-semibold text-white">{t('settings.strategy.title')}</h2>
                    <p className="mt-1 text-sm text-gray-500">
                        {t('settings.strategy.description')}
                    </p>
                    <div className="mt-3 flex gap-4">
                        {[
                            {value: 'tts', label: t('settings.strategy.tts_only')},
                            {value: 'tts_sts', label: t('settings.strategy.tts_sts')},
                        ].map((option) => (
                            <label
                                key={option.value}
                                className="flex cursor-pointer items-center gap-2 text-sm text-gray-300 transition hover:text-white"
                            >
                                <input
                                    type="radio"
                                    name="generation-strategy"
                                    checked={strategy === option.value}
                                    onChange={() => saveStrategy(option.value)}
                                    className="h-4 w-4 accent-sky-500"
                                />
                                {option.label}
                            </label>
                        ))}
                    </div>

                    {strategy === 'tts_sts' && stsEngines.length > 0 && (
                        <div className="mt-5">
                            <h3 className="text-sm font-semibold text-white">{t('settings.sts.title')}</h3>
                            <p className="mt-1 text-sm text-gray-500">
                                {t('settings.sts.description')}
                            </p>
                            <select
                                value={stsEngine}
                                onChange={(e) => saveStsEngine(e.target.value)}
                                className="mt-3 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                            >
                                {stsEngines.map((engine) => (
                                    <option key={engine.id} value={engine.id}>
                                        {engine.label} {engine.configured ? '' : t('settings.sts.not_installed')}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}

                    {defaultsMessage && (
                        <p className={`mt-4 text-sm ${defaultsMessage.ok ? 'text-emerald-400' : 'text-red-400'}`}>
                            {defaultsMessageText}
                        </p>
                    )}
                </section>

                <div className="space-y-4">
                    {engines.map((engine) => {
                        const status = statusText(engine);
                        const result = actionResults[engine.id];
                        return (
                            <section
                                key={engine.id}
                                className="rounded-2xl border border-white/10 bg-gray-900/50 p-6"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="flex items-center gap-3">
                                        <span
                                            className={`flex h-10 w-10 items-center justify-center rounded-xl ${
                                                engine.kind === 'local'
                                                    ? 'bg-emerald-500/20 text-emerald-400'
                                                    : 'bg-sky-500/20 text-sky-400'
                                            }`}
                                        >
                                            {engine.kind === 'local'
                                                ? <HardDrive size={20}/>
                                                : <Cloud size={20}/>}
                                        </span>
                                        <div>
                                            <h3 className="text-base font-semibold text-white">{engine.label}</h3>
                                            <span className="text-xs uppercase tracking-wide text-gray-500">
                                                {engine.kind === 'local' ? t('settings.badge_local') : t('settings.badge_cloud')}
                                            </span>
                                        </div>
                                    </div>
                                    <span className={`text-sm font-medium ${status.tone}`}>{status.label}</span>
                                </div>

                                {engine.has_credentials && (
                                    <div className="mt-4 space-y-3">
                                        <div className="flex flex-wrap gap-2">
                                            <div className="flex min-w-[280px] flex-1 gap-2">
                                                <input
                                                    type="password"
                                                    value={apiKeys[engine.id] ?? ''}
                                                    onChange={(e) => setApiKey(engine.id, e.target.value)}
                                                    placeholder={
                                                        engine.source === 'user'
                                                            ? t('settings.key.current_placeholder', {masked: engine.masked})
                                                            : t('settings.key.placeholder')
                                                    }
                                                    className="flex-1 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() => saveCredential(engine)}
                                                    disabled={busy === `save-${engine.id}` || (apiKeys[engine.id] ?? '').trim().length < 20}
                                                    className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                                                >
                                                    {busy === `save-${engine.id}`
                                                        ? <Loader2 size={14} className="animate-spin"/>
                                                        : <KeyRound size={14}/>}
                                                    {t('settings.key.save_and_validate')}
                                                </button>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => testCredential(engine)}
                                                disabled={busy === `test-${engine.id}` || !engine.configured}
                                                className="inline-flex items-center gap-2 rounded-md border border-white/10 px-4 py-2 text-sm text-gray-300 transition hover:bg-white/5 disabled:cursor-not-allowed disabled:opacity-40"
                                            >
                                                {busy === `test-${engine.id}`
                                                    ? <Loader2 size={14} className="animate-spin"/>
                                                    : <RefreshCw size={14}/>}
                                                {t('settings.key.test')}
                                            </button>
                                            {engine.source === 'user' && (
                                                <button
                                                    type="button"
                                                    onClick={() => removeCredential(engine)}
                                                    disabled={busy === `remove-${engine.id}`}
                                                    className="inline-flex items-center gap-2 rounded-md border border-red-500/30 px-4 py-2 text-sm text-red-300 transition hover:bg-red-500/10 disabled:cursor-not-allowed disabled:opacity-40"
                                                >
                                                    <Trash2 size={14}/>
                                                    {t('settings.key.remove')}
                                                </button>
                                            )}
                                        </div>

                                        {result && (
                                            <div
                                                className={`rounded-lg border px-3 py-2 text-sm ${
                                                    result.ok
                                                        ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                                                        : 'border-red-500/30 bg-red-500/10 text-red-300'
                                                }`}
                                            >
                                                {result.message}
                                            </div>
                                        )}

                                        {engine.id === 'fish' && (
                                            <div className="pt-1">
                                                <label
                                                    htmlFor="fish-model"
                                                    className="block text-xs font-medium uppercase tracking-wide text-gray-500"
                                                >
                                                    {t('settings.fish_model.title')}
                                                </label>
                                                <select
                                                    id="fish-model"
                                                    value={selectedFishModel}
                                                    onChange={(e) => saveFishModel(e.target.value)}
                                                    className="mt-2 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                                                >
                                                    {Object.entries(fishModels).map(([value, label]) => (
                                                        <option key={value} value={value}>
                                                            {label}
                                                        </option>
                                                    ))}
                                                </select>
                                                {fishMessage && (
                                                    <p className={`mt-2 text-sm ${fishMessage.ok ? 'text-emerald-400' : 'text-red-400'}`}>
                                                        {t(fishMessage.messageKey)}
                                                    </p>
                                                )}
                                            </div>
                                        )}

                                        {engine.id === 'elevenlabs' && (
                                            <button
                                                type="button"
                                                onClick={() => importVoices(engine)}
                                                disabled={busy === `import-${engine.id}` || !engine.configured}
                                                className="rounded-md border border-emerald-500/30 px-4 py-2 text-sm text-emerald-300 transition hover:bg-emerald-500/10 disabled:cursor-not-allowed disabled:opacity-40"
                                            >
                                                {busy === `import-${engine.id}` ? t('settings.key.importing') : t('settings.key.import_elevenlabs')}
                                            </button>
                                        )}

                                        {KEY_URLS[engine.id] && (
                                            <a
                                                href={KEY_URLS[engine.id]}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="block text-xs text-gray-500 underline transition hover:text-gray-300"
                                            >
                                                {t('settings.key.get_api_key', {engine: engine.label})}
                                            </a>
                                        )}
                                    </div>
                                )}

                                {engine.kind === 'local' && (
                                    <div className="mt-3 space-y-2">
                                        {localNotes[engine.id] && (
                                            <p className="text-xs text-gray-500">{localNotes[engine.id]}</p>
                                        )}
                                        {/* Motor com instalação MANUAL (auto_install=false —
                                            Fish Speech V1, Drama-3): botão no card */}
                                        {engine.auto_install === false && !engine.configured && (
                                            <div className="space-y-2">
                                                <button
                                                    type="button"
                                                    onClick={() => installManual(engine.id)}
                                                    disabled={manualInstall?.engine === engine.id && manualInstall.payload.status === 'running'}
                                                    className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                                                >
                                                    {manualInstall?.engine === engine.id && manualInstall.payload.status === 'running'
                                                        ? <Loader2 size={14} className="animate-spin"/>
                                                        : <PackageOpen size={14}/>}
                                                    {t('settings.manual_install.button')}
                                                </button>
                                                {result && !result.ok && (
                                                    <div className="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
                                                        {result.message}
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                        <ModelLoadControls
                                            engineId={engine.id}
                                            entry={localStatus[engine.id]}
                                            busy={busy === `model-${engine.id}`}
                                            result={actionResults[`model-${engine.id}`]}
                                            onLoad={() => loadModel(engine, 'tts')}
                                            onEject={() => ejectModel(engine)}
                                        />
                                        <div className="rounded-lg border border-white/10 bg-gray-900/60 px-3 py-2 text-xs text-gray-400">
                                            {localStatus[engine.id]?.status === 'ready' ? (
                                                <span className="text-emerald-400">
                                                    {engine.id.startsWith('fish_speech') ? t('settings.local.server_active') : t('settings.local.model_resident')}
                                                </span>
                                            ) : localStatus[engine.id]?.status === 'loading' ? (
                                                <span className="text-amber-400">
                                                    {statusMessage(localStatus[engine.id]) ?? t('settings.local.loading')}
                                                </span>
                                            ) : localStatus[engine.id]?.status === 'down' ? (
                                                <span className="text-amber-400">
                                                    {statusMessage(localStatus[engine.id]) ?? t('settings.local.down')}
                                                </span>
                                            ) : localStatus[engine.id]?.status === 'error' ? (
                                                <span className="text-red-400">{statusError(localStatus[engine.id])}</span>
                                            ) : (
                                                <span>{t('settings.local.checking')}</span>
                                            )}
                                            {INSTALL_COMMANDS[engine.id] && localStatus[engine.id]?.status === 'error' && (
                                                <div className="mt-1 text-gray-500">
                                                    {t('settings.local.install_label')}{' '}
                                                    <code className="text-gray-400">{INSTALL_COMMANDS[engine.id]}</code>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                )}
                            </section>
                        );
                    })}
                </div>

                {strategy === 'tts_sts' && stsEngines.length > 0 && (
                    <div className="space-y-4">
                        <h2 className="text-base font-semibold text-white">{t('settings.sts.local_engines_title')}</h2>                        {stsEngines.map((engine) => (
                            <section
                                key={engine.id}
                                className="rounded-2xl border border-white/10 bg-gray-900/50 p-6"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="flex items-center gap-3">
                                        <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-400">
                                            <HardDrive size={20}/>
                                        </span>
                                        <div>
                                            <h3 className="text-base font-semibold text-white">{engine.label}</h3>
                                            <span className="text-xs uppercase tracking-wide text-gray-500">
                                                {t('settings.sts.badge')}
                                            </span>
                                        </div>
                                    </div>
                                    <span className={`text-sm font-medium ${statusText(engine).tone}`}>
                                        {statusText(engine).label}
                                    </span>
                                </div>

                                <div className="mt-3 space-y-2">
                                    {localNotes[engine.id] && (
                                        <p className="text-xs text-gray-500">{localNotes[engine.id]}</p>
                                    )}
                                    <ModelLoadControls
                                        engineId={engine.id}
                                        entry={localStatus[engine.id]}
                                        busy={busy === `model-${engine.id}`}
                                        result={actionResults[`model-${engine.id}`]}
                                        onLoad={() => loadModel(engine, 'sts')}
                                        onEject={() => ejectModel(engine)}
                                    />
                                    <div className="rounded-lg border border-white/10 bg-gray-900/60 px-3 py-2 text-xs text-gray-400">
                                        {localStatus[engine.id]?.status === 'ready' ? (
                                            <span className="text-emerald-400">{t('settings.local.model_resident')}</span>
                                        ) : localStatus[engine.id]?.status === 'loading' ? (
                                            <span className="text-amber-400">
                                                {statusMessage(localStatus[engine.id]) ?? t('settings.local.loading')}
                                            </span>
                                        ) : localStatus[engine.id]?.status === 'down' ? (
                                            <span className="text-amber-400">
                                                {statusMessage(localStatus[engine.id]) ?? t('settings.local.down')}
                                            </span>
                                        ) : localStatus[engine.id]?.status === 'error' ? (
                                            <span className="text-red-400">{statusError(localStatus[engine.id])}</span>
                                        ) : (
                                            <span>{t('settings.local.checking')}</span>
                                        )}
                                        {INSTALL_COMMANDS[engine.id] && localStatus[engine.id]?.status === 'error' && (
                                                <div className="mt-1 text-gray-500">
                                                    {t('settings.local.install_label')}{' '}
                                                    <code className="text-gray-400">{INSTALL_COMMANDS[engine.id]}</code>
                                                </div>
                                            )}
                                    </div>
                                </div>
                            </section>
                        ))}
                    </div>
                )}

                {/* Categoria Sing (música — módulo de músicas): YuE2 via
                    ComfyUI com instalação manual dos MODELOS e placa em uso */}
                {singEngines.length > 0 && (
                    <div className="space-y-4">
                        <h2 className="text-base font-semibold text-white">{t('settings.sing.local_engines_title')}</h2>
                        {singEngines.map((engine) => (
                            <section
                                key={engine.id}
                                className="rounded-2xl border border-white/10 bg-gray-900/50 p-6"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="flex items-center gap-3">
                                        <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-400">
                                            <Music size={20}/>
                                        </span>
                                        <div>
                                            <h3 className="text-base font-semibold text-white">{engine.label}</h3>
                                            <span className="text-xs uppercase tracking-wide text-gray-500">
                                                {t('settings.sing.badge')}
                                            </span>
                                        </div>
                                    </div>
                                    <span className={`text-sm font-medium ${
                                        engine.installed ? 'text-emerald-400' : engine.comfyui_present ? 'text-amber-400' : 'text-red-400'
                                    }`}>
                                        {engine.installed
                                            ? t('settings.sing.installed')
                                            : engine.comfyui_present
                                                ? t('settings.sing.models_pending')
                                                : t('settings.sing.comfyui_missing')}
                                    </span>
                                </div>

                                <div className="mt-3 space-y-2">
                                    {localNotes[engine.id] && (
                                        <p className="text-xs text-gray-500">{localNotes[engine.id]}</p>
                                    )}

                                    {/* Instalação MANUAL dos modelos (padrão Drama-3) */}
                                    {engine.auto_install === false && !engine.installed && (
                                        <div className="space-y-2">
                                            <button
                                                type="button"
                                                onClick={() => installManual(engine.id)}
                                                disabled={manualInstall?.engine === engine.id && manualInstall.payload.status === 'running'}
                                                className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                                            >
                                                {manualInstall?.engine === engine.id && manualInstall.payload.status === 'running'
                                                    ? <Loader2 size={14} className="animate-spin"/>
                                                    : <PackageOpen size={14}/>}
                                                {t('settings.sing.install_button')}
                                            </button>
                                            {actionResults[engine.id] && !actionResults[engine.id].ok && (
                                                <div className="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
                                                    {actionResults[engine.id].message}
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {/* Estado do servidor (placa da policy — REGRAS §5) */}
                                    <div className="rounded-lg border border-white/10 bg-gray-900/60 px-3 py-2 text-xs text-gray-400">
                                        {comfyui?.device_name ? (
                                            <span className="text-emerald-400">
                                                {t('settings.sing.server_active', {device: comfyui.device_name})}
                                            </span>
                                        ) : (
                                            <span>{t('settings.sing.server_down')}</span>
                                        )}
                                        {comfyui?.device_name && (
                                            <span className="text-gray-500">
                                                {' '}
                                                — {t('settings.sing.server_device_detail')}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </section>
                        ))}
                    </div>
                )}
                </>
                )}
                </div>
                </div>
            </div>

            {/* Passo a passo da instalação: automática dos pendentes ou manual
                de um motor (mesmo modal, payloads do mesmo contrato) */}
            {(install && install.status !== 'idle' && install.status !== 'blocked' ? install
                : manualInstall && manualInstall.payload.status !== 'idle' && manualInstall.payload.status !== 'blocked'
                    ? manualInstall.payload : null) && (
                <InstallStepsModal
                    install={install && install.status !== 'idle' && install.status !== 'blocked'
                        ? install
                        : manualInstall!.payload}
                    onClose={() => {
                        setInstall(null);
                        setManualInstall(null);
                        router.reload({preserveScroll: true});
                    }}
                />
            )}
        </AppLayout>
    );
}
