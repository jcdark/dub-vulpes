import AppLayout from '@/Layouts/AppLayout';
import { AddReferenceVoiceModal, ReferenceVoiceOption } from '@/Components/Editor/ReferenceVoiceModal';
import InstallStepsModal from '@/Components/Settings/InstallStepsModal';
import type { InstallStatusPayload } from '@/Components/Settings/settingsEnginesTypes';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { AudioLines, BookOpen, Cloud, Cpu, HardDrive, KeyRound, Loader2, MemoryStick, Microchip, Pause, PencilLine, Play, Plus } from 'lucide-react';
import { Head, Link, usePage } from '@inertiajs/react';
import axios from 'axios';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface ProjectVoice {
    id: number;
    name: string;
    avatar_url: string | null;
}

interface LastProject {
    id: number;
    name: string;
    description: string | null;
    cover_url: string | null;
    duration: number;
    chapter: { id: number; name: string } | null;
    voices: ProjectVoice[];
}

interface ReferenceVoice {
    id: number;
    name: string;
    avatar_url: string | null;
    audio_url: string;
}

interface Engine {
    id: string;
    label: string;
    kind: 'cloud' | 'local';
    configured: boolean;
    role: 'tts' | 'sts';
    runtime: string | null;
}

interface StatusEntry {
    status: 'idle' | 'loading' | 'ready' | 'error' | 'down';
    roles: string[];
    error: string | null;
    message?: string;
}

interface Gpu {
    name: string;
    vram_total_mb: number;
    vram_used_mb: number;
}

/** Uma linha do "Modelos em memória": servidor dedicado (processo próprio)
    ou modelo do registry do ai-runner (pesos medidos pelo runner). */
interface ModelMemory {
    id: string;
    label: string;
    state: string;
    device: string | null;
    /** Nome amigável da placa ("NVIDIA GeForce RTX 4060 Ti") — resolvido pelo runner. */
    device_name: string | null;
    vram_mb: number | null;
    ram_mb: number | null;
    weights_mb: number | null;
}

interface Hardware {
    gpus: Gpu[];
    /** Índice da GPU principal (política de GPU); null = não sabemos ainda. */
    primary_gpu?: number | null;
    ram: { total_mb: number | null; used_mb: number | null };
    cpu_percent: number | null;
    /** Modelos residentes agora; undefined = ainda não medido (cache frio). */
    models?: ModelMemory[];
    captured_at: string;
}

interface Props {
    lastProject: LastProject | null;
    referenceVoices: ReferenceVoice[];
    engines: Engine[];
    status: Record<string, StatusEntry>;
    hardware: Hardware;
}

const formatDuration = (seconds: number) => {
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    const s = Math.round(seconds % 60);
    return h > 0 ? `${h}h ${m}min` : m > 0 ? `${m}min ${s}s` : `${s}s`;
};

const gb = (mb: number | null | undefined) => `${((mb ?? 0) / 1024).toFixed(1)} GB`;

export default function Dashboard({
    lastProject,
    referenceVoices: initialReferenceVoices,
    engines,
    status: initialStatus,
    hardware: initialHardware,
}: Props) {
    const { t } = useTranslation();
    const { isDesktop, hfTokenSet } = usePage().props as { isDesktop: boolean; hfTokenSet: boolean };
    const [status, setStatus] = useState(initialStatus);
    const [hardware, setHardware] = useState(initialHardware);
    const [referenceVoices, setReferenceVoices] = useState(initialReferenceVoices);
    const [createVoiceOpen, setCreateVoiceOpen] = useState(false);
    const [busyEngine, setBusyEngine] = useState<string | null>(null);
    const [modelError, setModelError] = useState<string | null>(null);
    const [playingVoice, setPlayingVoice] = useState<number | null>(null);
    const [selectedEngineId, setSelectedEngineId] = useState(engines[0]?.id ?? null);
    const audioRef = useRef<HTMLAudioElement | null>(null);

    // Desktop: token do Hugging Face obrigatório antes dos motores locais.
    // Sem token, modal na tela inicial pedindo o valor (com o link de geração);
    // salvo o token, a instalação automática dos motores dispara na hora.
    const [tokenModalOpen, setTokenModalOpen] = useState(() => isDesktop && !hfTokenSet);
    const [hfToken, setHfToken] = useState('');
    const [tokenError, setTokenError] = useState<string | null>(null);
    const [savingToken, setSavingToken] = useState(false);
    const [install, setInstall] = useState<InstallStatusPayload | null>(null);
    const installStartedRef = useRef(false);

    const triggerEnginesInstall = () => {
        if (installStartedRef.current) return;
        installStartedRef.current = true;
        axios
            .post(route('settings.engines.install.start'), {})
            .then(({ data }) => {
                if (data.status === 'running') setInstall(data as InstallStatusPayload);
            })
            .catch(() => {});
    };

    const saveToken = async () => {
        const value = hfToken.trim();
        if (!value.startsWith('hf_') || value.length < 23) {
            setTokenError(t('dashboard.hf_token.invalid'));
            return;
        }
        setSavingToken(true);
        setTokenError(null);
        try {
            const { data } = await axios.post(route('settings.hf-token.store'), { token: value });
            if (data.ok) {
                setTokenModalOpen(false);
                triggerEnginesInstall();
            } else {
                setTokenError(t(data.message_key ?? 'dashboard.hf_token.invalid'));
            }
        } catch {
            setTokenError(t('dashboard.hf_token.invalid'));
        } finally {
            setSavingToken(false);
        }
    };

    // Polling do passo a passo enquanto a instalação roda
    useEffect(() => {
        if (install?.status !== 'running') return;

        const timer = window.setInterval(() => {
            axios
                .get(route('settings.engines.install.status'))
                .then(({ data }) => {
                    if (data.status !== 'running') window.clearInterval(timer);
                    setInstall((current) => (current ? data : current));
                })
                .catch(() => {});
        }, 3000);

        return () => window.clearInterval(timer);
    }, [install?.status]);

    // Status das engines vem vazio do server (o render não bloqueia mais
    // nos health checks): busca logo na montagem e depois acompanha as
    // cargas até estabilizar (ready/idle/error)
    const hasLoading = Object.values(status).some((entry) => entry.status === 'loading');
    useEffect(() => {
        axios
            .get(route('models.status'))
            .then((response) => setStatus(response.data))
            .catch(() => {});
    }, []);

    useEffect(() => {
        if (!hasLoading) return;

        const timer = setInterval(() => {
            axios
                .get(route('models.status'))
                .then((response) => setStatus(response.data))
                .catch(() => {});
        }, 3000);

        return () => clearInterval(timer);
    }, [hasLoading]);

    // Hardware é dinâmico: VRAM/RAM/CPU a cada 5s
    useEffect(() => {
        axios
            .get(route('hardware.status'))
            .then(({data}) => setHardware(data))
            .catch(() => {});

        const timer = setInterval(() => {
            axios
                .get(route('hardware.status'))
                .then(({data}) => setHardware(data))
                .catch(() => {});
        }, 5000);

        return () => clearInterval(timer);
    }, []);

    const runModelAction = async (engine: Engine, path: string, payload: Record<string, string>): Promise<boolean> => {
        setBusyEngine(engine.id);
        setModelError(null);
        try {
            const response = await axios.post(route(path), payload);
            setStatus(response.data);
            return true;
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? (error.response?.data?.error ?? error.response?.data?.message ?? t('dashboard.operation_failed'))
                : t('dashboard.operation_failed');
            setModelError(`${engine.label}: ${message}`);
            return false;
        } finally {
            setBusyEngine(null);
        }
    };

    const loadEngine = async (engine: Engine) => {
        const ok = await runModelAction(engine, 'models.switch', { role: engine.role, engine: engine.id });

        // Carregar pelo card também define o motor como padrão do papel
        // (mesmo efeito de Configurações → Engine de voz padrão)
        if (ok) {
            const key = engine.role === 'sts' ? 'default_sts_engine' : 'default_tts_engine';
            axios.patch(route('settings.engines.defaults'), { [key]: engine.id }).catch(() => {});
        }
    };

    const ejectEngine = (engine: Engine) => runModelAction(engine, 'models.eject', { engine: engine.id });

    const playReference = (event: FormEvent, voice: ReferenceVoice) => {
        event.preventDefault();
        event.stopPropagation();
        if (playingVoice === voice.id) {
            audioRef.current?.pause();
            setPlayingVoice(null);
            return;
        }
        audioRef.current?.pause();
        const audio = new Audio(voice.audio_url);
        audio.onended = () => setPlayingVoice(null);
        audioRef.current = audio;
        setPlayingVoice(voice.id);
        audio.play().catch(() => setPlayingVoice(null));
    };

    const statusDot = (engine: Engine) => {
        if (engine.kind === 'cloud') {
            return engine.configured ? 'bg-emerald-400' : 'bg-gray-600';
        }
        const entry = status[engine.id];
        if (entry?.status === 'ready') return 'bg-emerald-400';
        if (entry?.status === 'loading') return 'bg-amber-400 animate-pulse';
        if (entry?.status === 'error') return 'bg-red-400';
        if (entry?.status === 'down') return 'bg-amber-400';
        return 'bg-gray-600';
    };

    const engineStatusLabel = (engine: Engine) => {
        if (engine.kind === 'cloud') {
            return engine.configured ? t('dashboard.cloud_connected') : t('dashboard.cloud_not_configured');
        }
        const state = status[engine.id]?.status ?? 'idle';
        return t(`dashboard.engine_status.${state}`);
    };

    const selectedEngine = engines.find((engine) => engine.id === selectedEngineId) ?? null;
    const selectedEntry = selectedEngine ? status[selectedEngine.id] : null;
    // Erro mostrado no painel: falha da ação síncrona (modelError) ou da
    // carga em segundo plano (job grava o motivo no status da engine)
    const panelError = modelError
        ?? (selectedEntry?.status === 'error' ? selectedEntry.error ?? null : null);

    // Elemento à direita do nome no painel: status (nuvem/ativo) ou ação.
    // Servers dedicados (runtime null, Fish Speech) seguem a mesma regra do
    // registry: pronto → Ejetar (encerra o processo), parado → Carregar.
    const panelAction = (engine: Engine) => {
        if (engine.kind === 'cloud') {
            const ok = engine.configured;
            return (
                <span className={`shrink-0 ${ok ? 'text-emerald-400' : 'text-gray-500'}`}>
                    {engineStatusLabel(engine)}
                </span>
            );
        }

        const entry = status[engine.id];

        if (entry?.status === 'loading' || busyEngine === engine.id) {
            return (
                <span className="inline-flex shrink-0 items-center gap-1.5 text-amber-400">
                    <Loader2 size={12} className="animate-spin" />
                    {t('dashboard.loading')}
                </span>
            );
        }

        if (entry?.status === 'error') {
            return (
                <button
                    type="button"
                    onClick={() => loadEngine(engine)}
                    className="shrink-0 rounded-md border border-white/10 px-2.5 py-1 text-gray-400 transition hover:border-sky-400/40 hover:text-sky-300"
                >
                    {t('dashboard.load')}
                </button>
            );
        }

        // 'down' traz roles apenas como dica de papel (allStatus inactive()):
        // servidor/modelo fora do ar nunca está residente
        const resident = entry?.status !== 'down'
            && ((entry?.roles?.length ?? 0) > 0 || entry?.status === 'ready');

        return resident ? (
            <button
                type="button"
                onClick={() => ejectEngine(engine)}
                className="shrink-0 rounded-md border border-white/10 px-2.5 py-1 text-gray-400 transition hover:border-red-400/40 hover:text-red-300"
            >
                {t('dashboard.eject')}
            </button>
        ) : (
            <button
                type="button"
                onClick={() => loadEngine(engine)}
                className="shrink-0 rounded-md border border-white/10 px-2.5 py-1 text-gray-400 transition hover:border-sky-400/40 hover:text-sky-300"
            >
                {t('dashboard.load')}
            </button>
        );
    };

    const ramPercent =
        hardware.ram.total_mb && hardware.ram.used_mb !== null
            ? Math.min(100, Math.round((hardware.ram.used_mb / hardware.ram.total_mb) * 100))
            : null;

    // Com lastProject null (conta sem projetos), route('projects.show')
    // receberia id undefined e o Ziggy lança "Missing required parameter"
    // no meio do render — tela branca em contas recém-criadas.
    const projectHref = lastProject
        ? lastProject.chapter
            ? route('editor.show', { project: lastProject.id, chapter: lastProject.chapter.id })
            : route('projects.show', { project: lastProject.id })
        : '#';

    return (
        <AppLayout>
            <Head title="Home" />

            <div className="grid grid-cols-12 gap-4">
                    {/* Hardware: GPU(s)/VRAM/RAM/CPU (atualiza a cada 5s) */}
                    <section className="col-span-12 rounded-2xl border border-white/10 bg-gray-900 p-4">
                        <div className="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-gray-500">
                            <Microchip size={14} className="text-sky-400" />
                            {t('dashboard.hardware.title')}
                        </div>

                        <div className="mt-3 flex flex-col gap-4 md:flex-row md:items-start md:gap-0">
                            {/* GPUs: empilha quando é uma; com 2+, lado a lado
                                (cada uma metade do espaço) e tag na principal */}
                            <div
                                className={
                                    hardware.gpus.length > 1
                                        ? 'min-w-0 flex-1 grid grid-cols-1 gap-3 md:grid-cols-2 md:pr-6'
                                        : 'min-w-0 flex-1 space-y-3 md:pr-6'
                                }
                            >
                                {hardware.gpus.length === 0 ? (
                                    <p className="text-sm text-gray-500">{t('dashboard.hardware.gpu_missing')}</p>
                                ) : (
                                    hardware.gpus.map((gpu, index) => (
                                        <div key={`${gpu.name}-${gpu.vram_total_mb}`}>
                                            <div className="flex items-center justify-between gap-2 text-xs">
                                                <span className="flex min-w-0 items-center gap-1.5 text-gray-300">
                                                    <MemoryStick size={12} className="shrink-0 text-sky-400" />
                                                    <span className="truncate" title={gpu.name}>{gpu.name}</span>
                                                    {hardware.primary_gpu === index && (
                                                        <span className="shrink-0 rounded bg-sky-500/20 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-sky-300">
                                                            {t('dashboard.hardware.primary_gpu')}
                                                        </span>
                                                    )}
                                                    {/* Apoio: as demais placas quando há mais de uma e a principal é conhecida */}
                                                    {hardware.gpus.length > 1
                                                        && hardware.primary_gpu !== null
                                                        && hardware.primary_gpu !== undefined
                                                        && hardware.primary_gpu !== index && (
                                                        <span className="shrink-0 rounded bg-white/10 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                                                            {t('dashboard.hardware.support_gpu')}
                                                        </span>
                                                    )}
                                                </span>
                                                <span className="shrink-0 tabular-nums text-gray-500">
                                                    {gb(gpu.vram_used_mb)} / {gb(gpu.vram_total_mb)} {t('dashboard.hardware.vram')}
                                                </span>
                                            </div>
                                            <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-white/10">
                                                <div
                                                    className="h-full rounded-full bg-sky-500 transition-all"
                                                    style={{width: `${Math.min(100, Math.round((gpu.vram_used_mb / Math.max(1, gpu.vram_total_mb)) * 100))}%`}}
                                                />
                                            </div>
                                        </div>
                                    ))
                                )}
                            </div>

                            {/* RAM e CPU compactas */}
                            <div className="md:w-56 md:border-l md:border-white/10 md:pl-6">
                                <div className="flex items-center justify-between text-xs">
                                    <span className="flex items-center gap-1.5 text-gray-300">
                                        <MemoryStick size={12} className="text-sky-400" />
                                        {t('dashboard.hardware.ram')}
                                    </span>
                                    <span className="tabular-nums text-gray-500">
                                        {gb(hardware.ram.used_mb)} / {gb(hardware.ram.total_mb)}
                                        {ramPercent !== null ? ` · ${ramPercent}%` : ''}
                                    </span>
                                </div>
                                <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-white/10">
                                    <div
                                        className="h-full rounded-full bg-emerald-500 transition-all"
                                        style={{width: `${ramPercent ?? 0}%`}}
                                    />
                                </div>
                            </div>

                            <div className="md:w-44 md:border-l md:border-white/10 md:pl-6">
                                <div className="flex items-center justify-between text-xs">
                                    <span className="flex items-center gap-1.5 text-gray-300">
                                        <Cpu size={12} className="text-sky-400" />
                                        {t('dashboard.hardware.cpu')}
                                    </span>
                                    <span className="tabular-nums text-gray-500">
                                        {hardware.cpu_percent !== null ? `${hardware.cpu_percent}%` : '—'}
                                    </span>
                                </div>
                                <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-white/10">
                                    <div
                                        className="h-full rounded-full bg-amber-500 transition-all"
                                        style={{width: `${hardware.cpu_percent ?? 0}%`}}
                                    />
                                </div>
                            </div>
                        </div>

                        {/* Modelos em memória: servidores dedicados (VRAM/RAM do
                            processo) + modelos do registry do runner (pesos) */}
                        {hardware.models !== undefined && (
                            <div className="mt-4 border-t border-white/10 pt-3">
                                <p className="text-[10px] font-semibold uppercase tracking-wide text-gray-500">
                                    {t('dashboard.hardware.loaded_models')}
                                </p>
                                {hardware.models.length === 0 ? (
                                    <p className="mt-2 text-xs text-gray-600">{t('dashboard.hardware.no_models')}</p>
                                ) : (
                                    <ul className="mt-2 grid grid-cols-1 gap-1.5 lg:grid-cols-2">
                                        {hardware.models.map((model) => (
                                            <li
                                                key={`${model.id}-${model.label}`}
                                                className="flex items-center justify-between gap-2 rounded-md bg-gray-800/60 px-2.5 py-1.5 text-xs"
                                            >
                                                <span className="flex min-w-0 items-center gap-1.5 text-gray-300">
                                                    <span
                                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${
                                                            model.state === 'ready' ? 'bg-emerald-400' : 'bg-amber-400 animate-pulse'
                                                        }`}
                                                    />
                                                    <span className="truncate" title={model.label}>{model.label}</span>
                                                </span>
                                                <span className="shrink-0 tabular-nums text-gray-500">
                                                    {(model.device_name ?? model.device) && (
                                                        <span className="text-gray-400">{model.device_name ?? model.device}</span>
                                                    )}
                                                    {/* VRAM real (medida no load); sem medição, o peso teórico */}
                                                    {(model.vram_mb !== null || model.weights_mb !== null) && (
                                                        <> · {gb(model.vram_mb ?? model.weights_mb)} {t('dashboard.hardware.vram')}</>
                                                    )}
                                                    {model.ram_mb !== null && (
                                                        <> · {gb(model.ram_mb)} {t('dashboard.hardware.ram')}</>
                                                    )}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        )}
                    </section>

                    {/* Último projeto editado → direto na tela de edição;
                        sem projetos, estado vazio com CTA para criar */}
                    {lastProject === null ? (
                        <section className="col-span-12 rounded-2xl border border-white/10 bg-gray-900 p-5 lg:col-span-6">
                            <div className="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-gray-500">
                                <BookOpen size={14} className="text-sky-400" />
                                {t('dashboard.last_edition')}
                            </div>
                            <div className="flex min-h-[220px] flex-col items-center justify-center gap-3 py-8 text-center">
                                <BookOpen size={28} className="text-gray-600" />
                                <p className="text-sm text-gray-500">
                                    {t('dashboard.projects_empty')}
                                </p>
                                <Link
                                    href={route('projects.index')}
                                    className="inline-flex items-center gap-1.5 rounded-md bg-sky-500 px-3 py-1.5 text-xs font-semibold text-gray-950 transition hover:bg-sky-400"
                                >
                                    {t('dashboard.projects_create')}
                                </Link>
                            </div>
                        </section>
                    ) : (
                    <Link
                        href={projectHref}
                        className="group col-span-12 rounded-2xl border border-white/10 bg-gray-900 p-5 transition hover:border-sky-400/40 lg:col-span-6"
                    >
                        <div className="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-gray-500">
                            <BookOpen size={14} className="text-sky-400" />
                            {t('dashboard.last_edition')}
                        </div>

                        <div className="mt-4 flex gap-4">
                            {lastProject.cover_url ? (
                                <img
                                    src={lastProject.cover_url}
                                    alt={lastProject.name}
                                    className="h-[355px] w-[200px] shrink-0 rounded-lg border border-white/10 object-cover"
                                />
                            ) : (
                                <div className="flex h-[355px] w-[200px] shrink-0 items-center justify-center rounded-lg border border-white/10 bg-gray-800 text-gray-600">
                                    <BookOpen size={28} />
                                </div>
                            )}

                            <div className="min-w-0 flex-1">
                                <h2 className="truncate text-lg font-semibold text-white transition group-hover:text-sky-300">
                                    {lastProject.name}
                                </h2>
                                {lastProject.description && (
                                    <p className="mt-1 line-clamp-2 text-sm text-gray-500">{lastProject.description}</p>
                                )}

                                {lastProject.chapter && (
                                    <p className="mt-2 inline-flex max-w-full items-center gap-1.5 rounded-full border border-white/10 bg-gray-800 px-2.5 py-1 text-xs text-gray-300">
                                        <PencilLine size={12} className="shrink-0 text-sky-400" />
                                        <span className="truncate">{t('dashboard.chapter', {name: lastProject.chapter.name})}</span>
                                    </p>
                                )}
                                {lastProject.duration > 0 && (
                                    <span className="ml-2 text-xs text-gray-500">
                                        {formatDuration(lastProject.duration)}
                                    </span>
                                )}

                                {lastProject.voices.length > 0 && (
                                    <div className="mt-3 flex items-center gap-2">
                                        <div className="flex">
                                            {lastProject.voices.slice(0, 5).map((voice) => (
                                                <img
                                                    key={voice.id}
                                                    src={voice.avatar_url ?? ''}
                                                    alt={voice.name}
                                                    title={voice.name}
                                                    className="-ml-2 h-7 w-7 rounded-full border border-gray-900 bg-gray-800 object-cover first:ml-0"
                                                />
                                            ))}
                                            {lastProject.voices.length > 5 && (
                                                <span className="-ml-2 flex h-7 w-7 items-center justify-center rounded-full border border-gray-900 bg-gray-800 text-[10px] font-medium text-gray-400">
                                                    +{lastProject.voices.length - 5}
                                                </span>
                                            )}
                                        </div>
                                        <span className="text-xs text-gray-500">
                                            {t('dashboard.voices_used', {count: lastProject.voices.length})}
                                        </span>
                                    </div>
                                )}
                            </div>
                        </div>
                    </Link>
                    )}

                    {/* Últimas vozes de referência */}
                    <section className="col-span-12 rounded-2xl border border-white/10 bg-gray-900 p-5 sm:col-span-6 lg:col-span-3">
                        <div className="flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-gray-500">
                                <AudioLines size={14} className="text-sky-400" />
                                {t('dashboard.reference_voices')}
                            </div>
                            <button
                                type="button"
                                onClick={() => setCreateVoiceOpen(true)}
                                className="inline-flex shrink-0 items-center gap-1 rounded-md bg-sky-500 px-2.5 py-1.5 text-xs font-semibold text-gray-950 transition hover:bg-sky-400"
                            >
                                <Plus size={13} />
                                {t('dashboard.create_voice')}
                            </button>
                        </div>

                        {referenceVoices.length === 0 ? (
                            <p className="mt-4 text-sm text-gray-500">
                                {t('dashboard.reference_voices_empty')}
                            </p>
                        ) : (
                            <ul className="mt-4 space-y-3">
                                {referenceVoices.map((voice) => (
                                    <li key={voice.id} className="flex items-center gap-2.5">
                                        {voice.avatar_url ? (
                                            <img
                                                src={voice.avatar_url}
                                                alt={voice.name}
                                                className="h-8 w-8 shrink-0 rounded-full border border-white/10 object-cover"
                                            />
                                        ) : (
                                            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-white/10 bg-gray-800 text-xs font-semibold text-gray-400">
                                                {voice.name.slice(0, 2).toUpperCase()}
                                            </span>
                                        )}
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-sm text-gray-200">{voice.name}</span>
                                            <button
                                                type="button"
                                                onClick={(event) => playReference(event, voice)}
                                                className="flex items-center gap-1 text-xs text-gray-500 transition hover:text-sky-300"
                                            >
                                                {playingVoice === voice.id ? (
                                                    <>
                                                        <Pause size={11} /> {t('dashboard.stop')}
                                                    </>
                                                ) : (
                                                    <>
                                                        <Play size={11} /> {t('dashboard.listen')}
                                                    </>
                                                )}
                                            </button>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    {/* Motores do sistema: chips com ícone + status; ações no painel abaixo */}
                    <section className="col-span-12 rounded-2xl border border-white/10 bg-gray-900 p-5 sm:col-span-6 lg:col-span-3">
                        <div className="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-gray-500">
                            <Cpu size={14} className="text-sky-400" />
                            {t('dashboard.engines')}
                        </div>

                        <div className="mt-4 flex flex-wrap gap-2">
                            {engines.map((engine) => (
                                <button
                                    key={engine.id}
                                    type="button"
                                    onClick={() => setSelectedEngineId(engine.id)}
                                    className={`inline-flex max-w-full items-center gap-1.5 rounded-full border px-2.5 py-1.5 text-xs transition ${
                                        selectedEngineId === engine.id
                                            ? 'border-sky-400 text-white'
                                            : 'border-white/10 text-gray-400 hover:border-white/25 hover:text-white'
                                    }`}
                                    title={engine.label}
                                >
                                    {engine.kind === 'cloud' ? <Cloud size={12} className="shrink-0" /> : <HardDrive size={12} className="shrink-0" />}
                                    <span className="truncate">{engine.label}</span>
                                    <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${statusDot(engine)}`} />
                                </button>
                            ))}
                        </div>

                        {selectedEngine && (
                            <div className="mt-3 rounded-lg border border-white/10 bg-gray-900/60 px-3 py-2.5 text-xs">
                                {/* Nome + ação/status na mesma linha */}
                                <div className="flex items-center justify-between gap-2">
                                    <span className="truncate text-gray-300" title={selectedEngine.label}>
                                        {selectedEngine.label}
                                    </span>
                                    {panelAction(selectedEngine)}
                                </div>

                                {panelError && selectedEngine.kind === 'local' && (
                                    <p className="mt-2 text-red-400">{panelError}</p>
                                )}
                            </div>
                        )}
                    </section>
                </div>

            {/* Desktop: primeira abertura sem token do Hugging Face */}
            <Modal show={tokenModalOpen} onClose={() => setTokenModalOpen(false)} maxWidth="md" dark>
                <div className="p-6">
                    <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                        <KeyRound size={20} className="text-sky-400" />
                        {t('dashboard.hf_token.title')}
                    </h2>
                    <p className="mt-3 text-sm text-gray-400">
                        {t('dashboard.hf_token.description')}
                    </p>
                    <ol className="mt-4 list-decimal space-y-1.5 ps-5 text-sm text-gray-300">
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
                    <TextInput
                        type="text"
                        value={hfToken}
                        onChange={(e) => setHfToken(e.target.value)}
                        placeholder="hf_xxxxxxxxxxxxxxxxxxxx"
                        className="mt-4 block w-full"
                        autoFocus
                    />
                    {tokenError && (
                        <p className="mt-2 text-sm text-red-400">{tokenError}</p>
                    )}
                    <div className="mt-5 flex items-center justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setTokenModalOpen(false)}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {t('dashboard.hf_token.later')}
                        </button>
                        <PrimaryButton onClick={saveToken} disabled={savingToken || hfToken.trim().length === 0}>
                            {savingToken ? t('dashboard.hf_token.saving') : t('dashboard.hf_token.save')}
                        </PrimaryButton>
                    </div>
                </div>
            </Modal>

            {/* Instalação automática dos motores locais (pós-token) */}
            {install && (
                <InstallStepsModal install={install} onClose={() => setInstall(null)} />
            )}

            <AddReferenceVoiceModal
                show={createVoiceOpen}
                onClose={() => setCreateVoiceOpen(false)}
                onCreated={(voice: ReferenceVoiceOption) => {
                    setCreateVoiceOpen(false);
                    setReferenceVoices((prev) => [voice, ...prev].slice(0, 4));
                }}
            />
        </AppLayout>
    );
}
