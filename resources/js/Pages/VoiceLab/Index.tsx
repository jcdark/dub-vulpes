import {Head} from '@inertiajs/react';
import {
    AudioWaveform,
    CheckCircle2,
    Download,
    FlaskConical,
    Loader2,
    Mic,
    Pause,
    Play,
    Trash2,
    TriangleAlert,
    Upload,
    X,
} from 'lucide-react';
import axios from 'axios';
import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import AppLayout from '@/Layouts/AppLayout';
import ScreenSwitcher from '@/Components/ScreenSwitcher';
import PrimaryButton from '@/Components/PrimaryButton';
import {appAlert, appConfirm} from '@/Components/Dialog';
import AvatarSelect from '@/Components/AvatarSelect';
import LocalVoiceModal from '@/Components/LocalVoiceModal';
import GenerationStepsModal from '@/Components/Editor/GenerationStepsModal';
import {buildModalSteps, PlanProgress, PlanStep} from '@/Components/Editor/generationSteps';
import {startJobPolling} from '@/Components/Editor/useJobPolling';
import EngineKnobs from '@/Components/VoiceLab/EngineKnobs';
import MixReferenceModal, {MixSelection, ReferenceVoiceMeta} from '@/Components/VoiceLab/MixReferenceModal';

interface StsEngineMeta {
    id: string;
    label: string;
    runtime: string;
    schema: {key: string; type: 'int' | 'float'; min: number; max: number; step: number}[];
    defaults: Record<string, number>;
    configured: boolean;
}

/** Uma versão gerada — vive só em memória (blob do navegador); nada no servidor. */
interface LabGeneration {
    id: string;
    filename: string;
    mime: string;
    base64: string;
    blobUrl: string;
    engineLabel: string;
    referenceLabel: string;
    knobSummary: string;
    similarity: number | null;
    createdAt: string;
    promoted: boolean;
}

interface Props {
    stsEngines: StsEngineMeta[];
    defaultStsEngine: string;
    referenceVoices: ReferenceVoiceMeta[];
    localEngines: {id: string; label: string}[];
    similarityAvailable: boolean;
}

/** Knob que controla a distância do timbre original em cada motor. */
const DISTANCE_KNOB: Record<string, string> = {
    seed_vc: 'similarity_cfg_rate',
    chatterbox_vc: 'inference_cfg_rate',
};

const PRESETS: {key: 'subtle' | 'medium' | 'far'; cfg: number}[] = [
    {key: 'subtle', cfg: 0.15},
    {key: 'medium', cfg: 0.45},
    {key: 'far', cfg: 0.75},
];

const decodeBase64 = (base64: string): ArrayBuffer => {
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i += 1) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes.buffer;
};

/** Duração no cliente (evita upload para o servidor rejeitar). */
const probeDuration = (file: File): Promise<number> => new Promise((resolve) => {
    const url = URL.createObjectURL(file);
    const audio = new Audio();
    audio.preload = 'metadata';
    audio.onloadedmetadata = () => {
        URL.revokeObjectURL(url);
        resolve(audio.duration);
    };
    audio.onerror = () => {
        URL.revokeObjectURL(url);
        resolve(0);
    };
    audio.src = url;
});

const errorMessage = (error: unknown): string =>
    (error as {response?: {data?: {message?: string}}})?.response?.data?.message ?? '';

/**
 * Voice Lab — "Modificação de Voz": transforma um áudio de origem com o
 * timbre de uma voz de referência (ou da mistura experimental de duas
 * vozes) usando Seed-VC V2 × Chatterbox VC. EFÊMERA por design: as
 * configurações vivem só no estado da página, os áudios gerados ficam em
 * blobs na memória do navegador e o servidor apaga os arquivos na entrega
 * — nada é salvo em banco nem em tmp além do tempo da sessão. A versão só
 * vira voz do sistema pelo "Criar voz" (fluxo canônico voices.storeLocal).
 */
export default function VoiceLabIndex({stsEngines, defaultStsEngine, referenceVoices, localEngines, similarityAvailable}: Props) {
    const {t} = useTranslation('translation', {keyPrefix: 'voice_lab'});
    const {t: tSts} = useTranslation('translation', {keyPrefix: 'sts_calibration'});
    const {t: tSteps} = useTranslation('translation', {keyPrefix: 'generation_steps'});

    const [source, setSource] = useState<{file: File | null; url: string | null; duration: number | null; handle: string | null}>({
        file: null, url: null, duration: null, handle: null,
    });
    const [preparing, setPreparing] = useState(false);
    const [engineId, setEngineId] = useState(defaultStsEngine);
    // Knobs por motor (preservados ao trocar de motor) — só em memória
    const [valuesByEngine, setValuesByEngine] = useState<Record<string, Record<string, number>>>(
        () => Object.fromEntries(stsEngines.map((engine) => [engine.id, {...engine.defaults}])),
    );
    const [referenceMode, setReferenceMode] = useState<'single' | 'mix'>('single');
    const [referenceVoiceId, setReferenceVoiceId] = useState<number | null>(referenceVoices[0]?.id ?? null);
    const [mix, setMix] = useState<MixSelection | null>(null);
    const [mixOpen, setMixOpen] = useState(false);
    const [generating, setGenerating] = useState(false);
    const [genProgress, setGenProgress] = useState<PlanProgress | null>(null);
    const [generations, setGenerations] = useState<LabGeneration[]>([]);
    const [playingId, setPlayingId] = useState<string | null>(null);
    const [localVoiceOpen, setLocalVoiceOpen] = useState(false);
    const [localVoiceAudio, setLocalVoiceAudio] = useState<File | null>(null);
    const promoteTargetRef = useRef<string | null>(null);

    const fileInputRef = useRef<HTMLInputElement>(null);
    const audioRef = useRef<Audio | null>(null);
    const pollerRef = useRef<ReturnType<typeof startJobPolling> | null>(null);
    const blobUrlsRef = useRef<string[]>([]);

    const engineMeta = stsEngines.find((engine) => engine.id === engineId) ?? null;
    const mixValid = mix !== null && mix.voice_a_id !== mix.voice_b_id;
    const referenceReady = referenceMode === 'mix' ? mixValid : referenceVoiceId !== null;
    const canGenerate = Boolean(source.handle) && Boolean(engineMeta?.configured) && referenceReady && !preparing && !generating;

    // Sair da tela = perder tudo (blob URLs revoked, áudio parado, job sem dono)
    useEffect(() => () => {
        pollerRef.current?.stop();
        audioRef.current?.pause();
        blobUrlsRef.current.forEach((url) => URL.revokeObjectURL(url));
    }, []);

    const stopAudio = () => {
        audioRef.current?.pause();
        setPlayingId(null);
    };

    const playUrl = (url: string, id: string) => {
        audioRef.current?.pause();
        const player = new Audio(url);
        player.onended = () => setPlayingId(null);
        audioRef.current = player;
        setPlayingId(id);
        player.play().catch(() => setPlayingId(null));
    };

    const toggleGenerationPlay = (generation: LabGeneration) => {
        if (playingId === generation.id) {
            stopAudio();
            return;
        }
        playUrl(generation.blobUrl, generation.id);
    };

    const toggleReferencePlay = (voice: ReferenceVoiceMeta) => {
        if (!voice.audio_url) return;
        const id = `ref-${voice.id}`;
        if (playingId === id) {
            stopAudio();
            return;
        }
        playUrl(voice.audio_url, id);
    };

    /** Upload do áudio de origem → handle efêmero no servidor. */
    const pickSource = (file: File) => {
        void probeDuration(file).then((duration) => {
            if (duration < 5 || duration > 300) {
                void appAlert(t('source_range_error'), {danger: true});
                return;
            }
            if (source.url) URL.revokeObjectURL(source.url);
            const url = URL.createObjectURL(file);
            blobUrlsRef.current.push(url);
            setSource({file, url, duration, handle: null});
            setPreparing(true);

            const form = new FormData();
            form.append('audio', file);
            axios
                .post(route('voiceLab.prepare'), form, {headers: {'Content-Type': 'multipart/form-data'}})
                .then(({data}) => setSource((prev) => ({...prev, handle: String(data.id)})))
                .catch((error) => {
                    void appAlert(errorMessage(error) || t('source_load_error'), {danger: true});
                    setSource({file: null, url: null, duration: null, handle: null});
                })
                .finally(() => setPreparing(false));
        });
    };

    /** Atalhos de intensidade: ajustam o knob de distância do motor. */
    const applyPreset = (cfg: number) => {
        if (!engineMeta) return;
        const key = DISTANCE_KNOB[engineMeta.id];
        const entry = engineMeta.schema.find((item) => item.key === key);
        if (!key || !entry) return;

        const snapped = Number((Math.round(cfg / entry.step) * entry.step).toFixed(4));
        const clamped = Math.min(entry.max, Math.max(entry.min, snapped));
        setValuesByEngine((prev) => ({...prev, [engineMeta.id]: {...prev[engineMeta.id], [key]: clamped}}));
    };

    /** Resumo curto do knob de distância para o card ("Similaridade: 0.35"). */
    const knobSummary = (engine: StsEngineMeta | null, values: Record<string, number>): string => {
        if (!engine) return '';
        const key = DISTANCE_KNOB[engine.id];
        if (!key || values[key] === undefined) return '';
        return `${tSts(`params.${key}`)}: ${values[key]}`;
    };

    const stopGenerationPoll = () => {
        pollerRef.current?.stop();
        setGenerating(false);
    };

    const startPolling = (jobId: string, createdAt: string) => {
        const poller = startJobPolling<{
            status?: string;
            stage?: string | null;
            error?: string | null;
            steps?: PlanStep[];
            audio_base64?: string;
            mime?: string;
            filename?: string;
            similarity?: number | null;
            engine_label?: string;
            reference_label?: string;
        }>({
            statusUrlFor: (id) => route('voiceLab.generations.status', id),
            intervalMs: 1500,
            maxFailures: 3,
            maxDurationMs: 15 * 60 * 1000,
            authLostOn401: true,
            onAuthLost: () => {
                setGenProgress(null);
                window.location.reload();
            },
            onStatus: (data, api) => {
                const status = String(data.status ?? 'queued');
                setGenProgress({
                    steps: data.steps ?? [],
                    stage: data.stage ?? null,
                    status,
                    error: data.error ?? null,
                });

                if (status === 'ready') {
                    stopGenerationPoll();

                    if (data.audio_base64) {
                        const mime = String(data.mime ?? 'audio/mpeg');
                        const url = URL.createObjectURL(new Blob([decodeBase64(String(data.audio_base64))], {type: mime}));
                        blobUrlsRef.current.push(url);
                        setGenerations((prev) => [
                            {
                                id: String(data.id),
                                filename: String(data.filename ?? 'modificacao-voz.mp3'),
                                mime,
                                base64: String(data.audio_base64 ?? ''),
                                blobUrl: url,
                                engineLabel: String(data.engine_label ?? engineMeta?.label ?? engineId),
                                referenceLabel: String(data.reference_label ?? ''),
                                knobSummary: knobSummary(engineMeta, valuesByEngine[engineId] ?? {}),
                                similarity: typeof data.similarity === 'number' ? data.similarity : null,
                                createdAt,
                                promoted: false,
                            },
                            ...prev,
                        ]);
                        setGenProgress(null);
                    } else {
                        // entrega única já consumida (polling atrasado)
                        setGenProgress(null);
                        void appAlert(t('delivery_lost'), {danger: true});
                    }
                } else if (status === 'failed') {
                    // modal permanece aberto mostrando o erro (fecha no botão)
                    stopGenerationPoll();
                }
            },
            onGiveUp: () => {
                stopGenerationPoll();
                setGenProgress((current) => current
                    ? {...current, error: current.error ?? t('generate_error')}
                    : current);
            },
        });
        pollerRef.current = poller;
        poller.begin(jobId);
    };

    const generate = async () => {
        if (!canGenerate || !engineMeta) return;

        stopAudio();
        setGenerating(true);
        setGenProgress({steps: [], stage: null, status: 'queued', error: null});
        const createdAt = new Date().toISOString();

        try {
            const {data} = await axios.post(route('voiceLab.generate'), {
                source_id: source.handle,
                engine: engineId,
                reference_voice_id: referenceMode === 'single' ? referenceVoiceId : undefined,
                mix: referenceMode === 'mix' && mix
                    ? {voice_a_id: mix.voice_a_id, voice_b_id: mix.voice_b_id, ratio: mix.ratio}
                    : undefined,
                params: valuesByEngine[engineId] ?? {},
            });
            startPolling(String(data.job), createdAt);
        } catch (requestError) {
            const message = errorMessage(requestError) || t('generate_error');
            setGenProgress(null);
            setGenerating(false);
            void appAlert(message, {danger: true});
        }
    };

    const deleteGeneration = async (generation: LabGeneration) => {
        const confirmed = await appConfirm(t('result_delete_confirm'), {danger: true});
        if (!confirmed) return;

        if (playingId === generation.id) stopAudio();
        URL.revokeObjectURL(generation.blobUrl);
        setGenerations((prev) => prev.filter((item) => item.id !== generation.id));
    };

    const downloadGeneration = (generation: LabGeneration) => {
        const link = document.createElement('a');
        link.href = generation.blobUrl;
        link.download = generation.filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
    };

    /** "Criar voz" no card: abre o fluxo canônico de voz local com o blob anexado. */
    const openCreateVoice = (generation: LabGeneration) => {
        stopAudio();
        promoteTargetRef.current = generation.id;
        const blob = new Blob([decodeBase64(generation.base64)], {type: generation.mime});
        setLocalVoiceAudio(new File([blob], generation.filename, {type: generation.mime}));
        setLocalVoiceOpen(true);
    };

    const onLocalVoiceCreated = () => {
        setLocalVoiceOpen(false);
        const targetId = promoteTargetRef.current;
        if (targetId) {
            setGenerations((prev) => prev.map((item) => (item.id === targetId ? {...item, promoted: true} : item)));
        }
        promoteTargetRef.current = null;
    };

    const openMixModal = () => {
        setMixOpen(true);
    };

    const confirmMix = (selection: MixSelection) => {
        setMix(selection);
        setReferenceMode('mix');
    };

    const clearMix = () => {
        setMix(null);
        setReferenceMode('single');
    };

    const mixLabel = () => {
        if (!mix) return '';
        const a = referenceVoices.find((voice) => voice.id === mix.voice_a_id)?.name ?? 'A';
        const b = referenceVoices.find((voice) => voice.id === mix.voice_b_id)?.name ?? 'B';
        return `${a} ${mix.ratio}% + ${b} ${100 - mix.ratio}%`;
    };

    const similarityTone = (similarity: number): string => {
        if (similarity < 0.4) return 'border-emerald-500/40 bg-emerald-500/10 text-emerald-300';
        if (similarity < 0.7) return 'border-amber-500/40 bg-amber-500/10 text-amber-300';
        return 'border-red-500/40 bg-red-500/10 text-red-300';
    };

    const disabledReason = !source.handle
        ? t('generate_need_source')
        : !engineMeta?.configured
            ? t('generate_need_engine')
            : !referenceReady
                ? t('generate_need_reference')
                : undefined;

    return (
        <AppLayout
            title={t('title')}
            actions={<ScreenSwitcher group="voices" />}
        >
            <Head title={t('title')}/>

            <div className="mb-6">
                <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                    <AudioWaveform size={20} className="text-sky-400"/>
                    {t('title')}
                </h2>
                <p className="mt-1 text-sm text-gray-500">{t('subtitle')}</p>
            </div>

            <div className="mb-5 flex items-start gap-2.5 rounded-xl border border-amber-500/30 bg-amber-500/5 px-4 py-3 text-sm text-amber-200/90">
                <TriangleAlert size={16} className="mt-0.5 shrink-0 text-amber-400"/>
                <span>{t('ephemeral_warning')}</span>
            </div>

            <div className="space-y-5">
                {/* Etapa 1 — áudio de origem */}
                <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                    <h3 className="text-sm font-semibold uppercase tracking-wide text-gray-300">{t('step_source')}</h3>
                    <p className="mt-1 text-xs text-gray-500">{t('source_hint')}</p>

                    <div className="mt-3">
                        {source.file === null ? (
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                disabled={preparing}
                                className="flex w-full items-center justify-center gap-2 rounded-md border border-dashed border-white/15 bg-gray-900/50 px-3 py-6 text-sm text-gray-400 transition hover:border-sky-400/50 hover:text-white disabled:opacity-50"
                            >
                                {preparing ? <Loader2 size={16} className="animate-spin text-sky-400"/> : <Upload size={16} className="text-sky-400"/>}
                                {preparing ? t('source_preparing') : t('source_pick')}
                            </button>
                        ) : (
                            <div className="flex flex-wrap items-center gap-3 rounded-md border border-emerald-500/30 bg-emerald-500/5 px-3 py-2.5">
                                <Mic size={14} className="shrink-0 text-emerald-400"/>
                                <span className="min-w-0 flex-1 truncate text-sm text-gray-200">{source.file.name}</span>
                                {source.duration !== null && (
                                    <span className="shrink-0 text-xs text-gray-500">{t('source_duration_seconds', {seconds: source.duration.toFixed(1)})}</span>
                                )}
                                {preparing ? (
                                    <span className="flex shrink-0 items-center gap-1 text-xs text-sky-300">
                                        <Loader2 size={12} className="animate-spin"/>
                                        {t('source_preparing')}
                                    </span>
                                ) : source.handle && (
                                    <span className="shrink-0 text-xs text-emerald-300">{t('source_ready')}</span>
                                )}
                                <audio controls preload="metadata" src={source.url ?? undefined} className="h-8 w-56"/>
                                <button
                                    type="button"
                                    onClick={() => fileInputRef.current?.click()}
                                    className="shrink-0 rounded-md border border-white/10 px-2 py-1 text-[11px] text-gray-400 transition hover:bg-white/5 hover:text-white"
                                >
                                    {t('source_replace')}
                                </button>
                            </div>
                        )}
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept=".mp3,.wav,.flac,.ogg,.m4a,audio/*"
                            className="hidden"
                            onChange={(e) => {
                                const file = e.target.files?.[0] ?? null;
                                e.target.value = '';
                                if (file) pickSource(file);
                            }}
                        />
                    </div>
                </section>

                {/* Etapa 2 — motor de timbre */}
                <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                    <h3 className="text-sm font-semibold uppercase tracking-wide text-gray-300">{t('step_engine')}</h3>
                    <p className="mt-1 text-xs text-gray-500">{t('engine_hint')}</p>

                    <div className="mt-3 flex flex-wrap items-center gap-3">
                        <select
                            value={engineId}
                            onChange={(e) => setEngineId(e.target.value)}
                            className="w-64 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        >
                            {stsEngines.map((engine) => (
                                <option key={engine.id} value={engine.id} disabled={!engine.configured}>
                                    {engine.label}{!engine.configured ? ` — ${t('engine_not_installed')}` : ''}
                                </option>
                            ))}
                        </select>
                    </div>
                </section>

                {/* Etapa 3 — voz de referência (biblioteca ou mistura) */}
                <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                    <h3 className="text-sm font-semibold uppercase tracking-wide text-gray-300">{t('step_reference')}</h3>

                    <div className="mt-3 flex items-center gap-2">
                        <button
                            type="button"
                            onClick={() => setReferenceMode('single')}
                            className={`flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium transition ${
                                referenceMode === 'single'
                                    ? 'border-sky-500/40 bg-sky-500/15 text-sky-300'
                                    : 'border-white/10 text-gray-400 hover:bg-white/5 hover:text-white'
                            }`}
                        >
                            <Mic size={13}/>
                            {t('mode_single')}
                        </button>
                        <button
                            type="button"
                            onClick={() => (mix ? setReferenceMode('mix') : setMixOpen(true))}
                            className={`flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium transition ${
                                referenceMode === 'mix'
                                    ? 'border-violet-500/40 bg-violet-500/15 text-violet-300'
                                    : 'border-white/10 text-gray-400 hover:bg-white/5 hover:text-white'
                            }`}
                        >
                            <FlaskConical size={13}/>
                            {t('mode_mix')}
                        </button>
                    </div>

                    <div className="mt-3">
                        {referenceMode === 'single' ? (
                            referenceVoices.length === 0 ? (
                                <p className="rounded-md border border-white/10 bg-gray-900/50 px-3 py-2.5 text-xs text-gray-500">
                                    {t('reference_library_empty')}
                                </p>
                            ) : (
                                <div className="flex items-center gap-2">
                                    <div className="w-72">
                                        <AvatarSelect
                                            id="voice-lab-reference"
                                            value={referenceVoiceId ?? ''}
                                            options={referenceVoices.map((voice) => ({value: voice.id, label: voice.name, avatarUrl: voice.avatar_url}))}
                                            onChange={(value) => setReferenceVoiceId(value === '' ? null : Number(value))}
                                            emptyLabel={t('reference_empty')}
                                        />
                                    </div>
                                    {referenceVoiceId !== null && (() => {
                                        const voice = referenceVoices.find((item) => item.id === referenceVoiceId);
                                        if (!voice?.audio_url) return null;
                                        return (
                                            <button
                                                type="button"
                                                onClick={() => toggleReferencePlay(voice)}
                                                className="flex shrink-0 items-center gap-1.5 rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-400 transition hover:bg-white/5 hover:text-white"
                                                title={t('preview_reference')}
                                            >
                                                {playingId === `ref-${voice.id}` ? <Pause size={12}/> : <Play size={12}/>}
                                            </button>
                                        );
                                    })()}
                                </div>
                            )
                        ) : (
                            <div className="flex flex-wrap items-center gap-2 rounded-md border border-violet-500/30 bg-violet-500/5 px-3 py-2.5">
                                <FlaskConical size={14} className="shrink-0 text-violet-400"/>
                                <span className="min-w-0 flex-1 truncate text-sm text-violet-200">
                                    <span className="text-[10px] font-semibold uppercase tracking-wide text-violet-300/70">{t('mix_chip_title')}: </span>
                                    {mixLabel()}
                                </span>
                                <button
                                    type="button"
                                    onClick={openMixModal}
                                    className="shrink-0 rounded-md border border-white/10 px-2 py-1 text-[11px] text-gray-400 transition hover:bg-white/5 hover:text-white"
                                >
                                    {t('mix_edit')}
                                </button>
                                <button
                                    type="button"
                                    onClick={clearMix}
                                    className="shrink-0 rounded-md border border-white/10 px-2 py-1 text-[11px] text-gray-400 transition hover:bg-white/5 hover:text-white"
                                    title={t('mix_remove')}
                                >
                                    <X size={12}/>
                                </button>
                            </div>
                        )}
                    </div>
                </section>

                {/* Intensidade + knobs do motor (efêmeros) */}
                <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                    <h3 className="text-sm font-semibold uppercase tracking-wide text-gray-300">{t('presets_title')}</h3>
                    <p className="mt-1 text-xs text-gray-500">{t('presets_hint')}</p>

                    <div className="mt-3 flex flex-wrap gap-2">
                        {PRESETS.map((preset) => (
                            <button
                                key={preset.key}
                                type="button"
                                onClick={() => applyPreset(preset.cfg)}
                                className="rounded-full border border-white/10 bg-gray-900/60 px-3 py-1.5 text-xs text-gray-300 transition hover:border-sky-400/50 hover:text-white"
                            >
                                {t(`preset_${preset.key}`)}
                            </button>
                        ))}
                    </div>

                    {engineMeta && (
                        <div className="mt-4">
                            <EngineKnobs
                                engineId={engineMeta.id}
                                schema={engineMeta.schema}
                                defaults={engineMeta.defaults}
                                values={valuesByEngine[engineMeta.id] ?? {}}
                                onChange={(key, value) => setValuesByEngine((prev) => ({
                                    ...prev,
                                    [engineMeta.id]: {...prev[engineMeta.id], [key]: value},
                                }))}
                                onReset={() => setValuesByEngine((prev) => ({
                                    ...prev,
                                    [engineMeta.id]: {...engineMeta.defaults},
                                }))}
                            />
                        </div>
                    )}
                </section>

                {/* Gerar */}
                <div className="flex items-center gap-3">
                    <PrimaryButton
                        onClick={() => void generate()}
                        disabled={!canGenerate}
                        title={disabledReason}
                        className="!bg-sky-500 !text-gray-950"
                    >
                        {generating ? (
                            <span className="flex items-center gap-2">
                                <Loader2 size={14} className="animate-spin"/>
                                {t('generating')}
                            </span>
                        ) : t('generate')}
                    </PrimaryButton>
                </div>

                {/* Versões geradas (lista, 1 por linha — efêmeras) */}
                <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                    <div className="flex items-baseline justify-between gap-3">
                        <h3 className="text-sm font-semibold uppercase tracking-wide text-gray-300">{t('results_title')}</h3>
                        {generations.length > 0 && (
                            <span className="text-xs text-gray-500">{t('results_count', {count: generations.length})}</span>
                        )}
                    </div>

                    {generations.length === 0 ? (
                        <div className="mt-3 rounded-lg border border-dashed border-white/10 px-4 py-8 text-center">
                            <p className="text-sm text-gray-400">{t('results_empty_title')}</p>
                            <p className="mx-auto mt-1 max-w-xl text-xs leading-snug text-gray-600">{t('results_empty_hint')}</p>
                            {!similarityAvailable && (
                                <p className="mx-auto mt-2 max-w-xl text-[11px] text-gray-600">{t('similarity_unavailable_hint')}</p>
                            )}
                        </div>
                    ) : (
                        <ul className="mt-3 flex flex-col gap-2">
                            {generations.map((generation, index) => (
                                <li
                                    key={generation.id}
                                    className="flex items-center justify-between gap-3 rounded-lg border border-white/10 bg-gray-900/60 px-4 py-2.5"
                                >
                                    <div className="flex min-w-0 items-center gap-3">
                                        <button
                                            type="button"
                                            onClick={() => toggleGenerationPlay(generation)}
                                            className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-sky-500/15 text-sky-400 transition hover:bg-sky-500/25"
                                            title={t('result_of') + ` #${generations.length - index}`}
                                        >
                                            {playingId === generation.id ? <Pause size={15}/> : <Play size={15}/>}
                                        </button>
                                        <div className="min-w-0">
                                            <p className="flex flex-wrap items-center gap-2 text-sm text-gray-200">
                                                <span className="font-medium">#{generations.length - index}</span>
                                                {generation.promoted && (
                                                    <span className="flex items-center gap-1 rounded-full border border-emerald-500/40 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-semibold text-emerald-300">
                                                        <CheckCircle2 size={10}/>
                                                        {t('result_created')}
                                                    </span>
                                                )}
                                                {generation.similarity !== null && (
                                                    <span
                                                        className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${similarityTone(generation.similarity)}`}
                                                        title={t('similarity_hint')}
                                                    >
                                                        {t('similarity_label')} ~{Math.round(generation.similarity * 100)}%
                                                    </span>
                                                )}
                                                {generation.similarity === null && similarityAvailable && (
                                                    <span className="text-[10px] text-gray-600">{t('similarity_missing')}</span>
                                                )}
                                            </p>
                                            <p className="mt-0.5 truncate text-[11px] text-gray-500">
                                                {generation.engineLabel}
                                                {generation.referenceLabel ? ` · ${generation.referenceLabel}` : ''}
                                                {generation.knobSummary ? ` · ${generation.knobSummary}` : ''}
                                            </p>
                                        </div>
                                    </div>

                                    <div className="flex shrink-0 items-center gap-1.5">
                                        {!generation.promoted && (
                                            <button
                                                type="button"
                                                onClick={() => openCreateVoice(generation)}
                                                className="flex items-center gap-1.5 rounded-md border border-emerald-500/40 bg-emerald-500/10 px-3 py-1.5 text-[11px] font-semibold text-emerald-300 transition hover:bg-emerald-500/20"
                                            >
                                                <Mic size={12}/>
                                                {t('result_create_voice')}
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => downloadGeneration(generation)}
                                            className="rounded-full p-2 text-gray-400 transition hover:bg-white/10 hover:text-white"
                                            title={t('result_download')}
                                        >
                                            <Download size={14}/>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => void deleteGeneration(generation)}
                                            className="rounded-full p-2 text-gray-400 transition hover:bg-red-500/10 hover:text-red-300"
                                            title={t('result_delete')}
                                        >
                                            <Trash2 size={14}/>
                                        </button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            <GenerationStepsModal
                show={genProgress !== null}
                steps={genProgress ? buildModalSteps(genProgress, tSteps) : []}
                error={genProgress?.error ?? null}
                onErrorDismiss={() => {
                    setGenProgress(null);
                    setGenerating(false);
                }}
            />

            <MixReferenceModal
                open={mixOpen}
                voices={referenceVoices}
                initial={mix}
                onClose={() => setMixOpen(false)}
                onConfirm={confirmMix}
            />

            <LocalVoiceModal
                open={localVoiceOpen}
                initialAudio={localVoiceAudio}
                onClose={() => {
                    setLocalVoiceOpen(false);
                    promoteTargetRef.current = null;
                }}
                onCreated={onLocalVoiceCreated}
                localEngines={localEngines}
            />
        </AppLayout>
    );
}
