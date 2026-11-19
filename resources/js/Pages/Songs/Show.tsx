import {Head, router} from '@inertiajs/react';
import {
    AudioLines,
    Check,
    ChevronDown,
    ChevronUp,
    Copy,
    Download,
    FileMusic,
    GripVertical,
    Loader2,
    Mic,
    Music,
    Music2,
    Pencil,
    Play,
    Plus,
    Save,
    Settings2,
    Star,
    Trash2,
    Upload,
    Wand2,
    X,
} from 'lucide-react';
import axios from 'axios';
import {FormEvent, useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {DndContext, KeyboardSensor, PointerSensor, closestCenter, useSensor, useSensors, type DragEndEvent} from '@dnd-kit/core';
import {SortableContext, arrayMove, useSortable, verticalListSortingStrategy, sortableKeyboardCoordinates} from '@dnd-kit/sortable';
import AppLayout from '@/Layouts/AppLayout';
import {appAlert, appConfirm} from '@/Components/Dialog';
import AvatarSelect, {type AvatarSelectOption} from '@/Components/AvatarSelect';
import EngineKnobs, {type ParamSchemaEntry} from '@/Components/VoiceLab/EngineKnobs';

interface SongPayload {
    id: number;
    project: {id: number; name: string};
    name: string;
    original_audio_path: string | null;
    original_audio_url: string | null;
    original_duration_seconds: number | null;
    vocal_audio_path: string | null;
    vocal_audio_url: string | null;
    instrumental_audio_path: string | null;
    instrumental_audio_url: string | null;
    extract_status: string;
    extract_error: string | null;
    active_audio_source: string;
    active_audio_url: string | null;
    style: string | null;
    last_params: Record<string, unknown> | null;
    score_abc_path: string | null;
    score_source: string | null;
    score_status: string;
    score_error: string | null;
}

interface LineEntry {
    id: number;
    position: number;
    romaji: string | null;
    lyrics_pt: string;
    section_tag: string | null;
}

interface GenerationEntry {
    id: number;
    engine: string;
    status: string;
    name: string | null;
    duration_seconds: number | null;
    is_favorite: boolean;
    similarity?: number | null;
    audio_url: string | null;
    created_at: string | null;
}

interface StsEngineOption {
    id: string;
    label: string;
    configured: boolean;
    schema: ParamSchemaEntry[];
    defaults: Record<string, number>;
}

interface SingingOptions {
    sts_engines: StsEngineOption[];
    voices: {id: number; name: string; avatar_url: string | null}[];
    reference_voices: {id: number; name: string; avatar_url: string | null; audio_url: string | null}[];
}

interface Props {
    song: SongPayload;
    lines: LineEntry[];
    generations: GenerationEntry[];
    singEngines: {id: string; label: string}[];
    defaultSingEngine: string;
    singingOptions: SingingOptions;
    stylePresets: {
        defaults: {name: string; style: string}[];
        saved: {name: string; style: string}[];
    };
}

const SECTION_TAGS = ['verse', 'pre-chorus', 'chorus', 'bridge', 'outro'];

// Defaults vencedores do skill /cover (REGRAS §7 do módulo)
const YUE2_DEFAULTS = {
    temperature: 0.7,
    top_p: 0.85,
    top_k: 50,
    steps: 32,
    cfg: 1.0,
    repetition_penalty: 1.2,
    sampler: 'dpm_2',
    scheduler: 'sgm_uniform',
    seed: 20261121,
};

const YUE2_RANGES: Record<string, {min: number; max: number; step: number}> = {
    temperature: {min: 0.1, max: 2, step: 0.05},
    top_p: {min: 0.05, max: 1, step: 0.05},
    top_k: {min: 1, max: 200, step: 1},
    steps: {min: 4, max: 150, step: 1},
    cfg: {min: 1, max: 12, step: 0.5},
    repetition_penalty: {min: 1, max: 2, step: 0.05},
};

// Plano de etapas por rota (mesmo contrato do job no backend)
const YUE2_STEPS = ['preparing', 'ejecting', 'vram', 'submitting', 'running', 'retrieving'];
const SYSTEM_STEPS = ['extracting', 'load', 'sts', 'mixing'];

/**
 * Estúdio da canção (módulo de dublagem de músicas — docs/MODULO_MUSICAS):
 * Áudio (upload + extração de vocal Demucs) | Grade de letra (Romaji | pt-BR)
 * | Partitura ABC | Configurações (YuE2 × Voz do sistema) | coluna de
 * resultados à direita.
 */
export default function SongsShow({
    song,
    lines,
    generations,
    singEngines,
    defaultSingEngine,
    singingOptions,
    stylePresets,
}: Props) {
    const {t} = useTranslation('translation', {keyPrefix: 'music'});

    // Header: renomear
    const [renaming, setRenaming] = useState(false);
    const [name, setName] = useState(song.name);
    const [savingName, setSavingName] = useState(false);

    // S1 — áudio
    const [audio, setAudio] = useState(song);
    const [uploading, setUploading] = useState(false);
    const [extractBusy, setExtractBusy] = useState(false);
    const fileInputRef = useRef<HTMLInputElement | null>(null);

    // S2 — grade de letra
    const [grid, setGrid] = useState<LineEntry[]>(lines);
    const [gridDirty, setGridDirty] = useState(false);
    const [savingGrid, setSavingGrid] = useState(false);
    const [previewOpen, setPreviewOpen] = useState(false);
    const [previewText, setPreviewText] = useState<string | null>(null);

    // S4 — partitura
    const [scoreStatus, setScoreStatus] = useState(song.score_status);
    const [scoreAbc, setScoreAbc] = useState<string | null>(null);
    const [scoreLines, setScoreLines] = useState<{text: string; editable: boolean}[] | null>(null);
    const [scoreDirty, setScoreDirty] = useState(false);
    const [savingScore, setSavingScore] = useState(false);

    // S3/S7 — painel de configurações
    const [engineMode, setEngineMode] = useState<'yue2' | 'system_voice'>('yue2');
    const [style, setStyle] = useState(song.style ?? '');
    const [seed, setSeed] = useState<number>(
        Number(song.last_params?.seed ?? YUE2_DEFAULTS.seed),
    );
    const [mode, setMode] = useState<string>(String(song.last_params?.mode ?? 'melody'));
    const [knobs, setKnobs] = useState<Record<string, number>>({
        temperature: Number(song.last_params?.temperature ?? YUE2_DEFAULTS.temperature),
        top_p: Number(song.last_params?.top_p ?? YUE2_DEFAULTS.top_p),
        top_k: Number(song.last_params?.top_k ?? YUE2_DEFAULTS.top_k),
        steps: Number(song.last_params?.steps ?? YUE2_DEFAULTS.steps),
        cfg: Number(song.last_params?.cfg ?? YUE2_DEFAULTS.cfg),
        repetition_penalty: Number(song.last_params?.repetition_penalty ?? YUE2_DEFAULTS.repetition_penalty),
    });
    const [useScore, setUseScore] = useState(false);
    const [presets, setPresets] = useState(stylePresets);
    const [presetNameOpen, setPresetNameOpen] = useState(false);
    const [presetName, setPresetName] = useState('');

    // S7 — voz do sistema
    const [voiceKind, setVoiceKind] = useState<'local' | 'reference'>('local');
    const [voiceId, setVoiceId] = useState<number | ''>(singingOptions.voices[0]?.id ?? '');
    const [stsEngine, setStsEngine] = useState<string>(
        singingOptions.sts_engines.find((engine) => engine.configured)?.id ?? singingOptions.sts_engines[0]?.id ?? 'seed_vc',
    );
    const [stsKnobs, setStsKnobs] = useState<Record<string, number>>({});
    const [vocalVolume, setVocalVolume] = useState(1);
    const [instrumentalVolume, setInstrumentalVolume] = useState(1);

    // Geração: acompanhamento + coluna de resultados
    const [items, setItems] = useState<GenerationEntry[]>(generations);
    const [busyGenerationId, setBusyGenerationId] = useState<number | null>(null);
    const [playingId, setPlayingId] = useState<number | null>(null);
    const [audioRef, setAudioRef] = useState<HTMLAudioElement | null>(null);
    const [tracking, setTracking] = useState<{id: number; engine: string; steps: string[]} | null>(null);
    const [trackingStatus, setTrackingStatus] = useState<{status: string; stage: string | null; error: string | null} | null>(null);

    const activeStsEngine = singingOptions.sts_engines.find((engine) => engine.id === stsEngine);

    // Reset dos knobs STS quando o motor muda (defaults do schema)
    useEffect(() => {
        if (activeStsEngine) {
            setStsKnobs({...activeStsEngine.defaults});
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [stsEngine]);

    useEffect(() => () => audioRef?.pause(), [audioRef]);

    const maxDuration = audio.original_duration_seconds
        ? Math.min(900, Math.max(10, audio.original_duration_seconds + 2))
        : null;

    /*
     |------------------------------------------------------------------
     | Polling: extração (S1), partitura (S4) e geração (coluna)
     |------------------------------------------------------------------
     */

    // Extração / partitura em andamento → polling do songs.status
    useEffect(() => {
        if (audio.extract_status !== 'processing' && scoreStatus !== 'processing') {
            return;
        }

        const timer = window.setInterval(() => {
            axios.get(route('songs.status', song.id)).then(({data}) => {
                setAudio((prev) => ({
                    ...prev,
                    extract_status: data.extract_status,
                    extract_error: data.extract_error,
                    vocal_audio_url: data.vocal_url,
                    instrumental_audio_url: data.instrumental_url,
                    active_audio_source: data.active_audio_source,
                }));
                setScoreStatus(data.score_status);

                if (data.extract_status === 'failed') {
                    void appAlert(data.extract_error ?? t('update_error'), {danger: true});
                }
                if (data.score_status === 'failed') {
                    void appAlert(data.score_error ?? t('update_error'), {danger: true});
                }
            }).catch(() => {});
        }, 2500);

        return () => window.clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [audio.extract_status, scoreStatus]);

    // Geração em acompanhamento → polling do status da geração
    useEffect(() => {
        if (!tracking) return;

        const timer = window.setInterval(() => {
            axios.get(route('song-generations.status', tracking.id)).then(({data}) => {
                setTrackingStatus({status: data.status, stage: data.stage, error: data.error});

                if (data.status === 'ready' || data.status === 'failed') {
                    window.clearInterval(timer);
                    setItems((prev) => prev.map((item) => (item.id === tracking.id ? {
                        ...item,
                        status: data.status,
                        name: data.name,
                        duration_seconds: data.duration_seconds,
                        audio_url: data.audio_url,
                        is_favorite: data.is_favorite,
                    } : item)));
                    setTracking(null);
                    setTrackingStatus(null);
                }
            }).catch(() => {});
        }, 2500);

        return () => window.clearInterval(timer);
    }, [tracking]);

    /*
     |------------------------------------------------------------------
     | Header
     |------------------------------------------------------------------
     */

    const submitRename = (event: FormEvent) => {
        event.preventDefault();
        if (!name.trim() || savingName) return;

        setSavingName(true);
        router.patch(route('songs.update', song.id), {name: name.trim()}, {
            onFinish: () => setSavingName(false),
            onError: (errors) => {
                setSavingName(false);
                setName(song.name);
                void appAlert(errors.name ?? t('rename_error'), {danger: true});
            },
        });
    };

    /*
     |------------------------------------------------------------------
     | S1 — áudio
     |------------------------------------------------------------------
     */

    const handleUpload = async (file: File) => {
        setUploading(true);
        try {
            const formData = new FormData();
            formData.append('audio', file);
            const {data} = await axios.post(route('songs.audio.store', song.id), formData);
            setAudio((prev) => ({
                ...prev,
                original_audio_url: data.audio_url,
                original_duration_seconds: data.duration_seconds,
                extract_status: 'pending',
                active_audio_source: 'original',
                vocal_audio_url: null,
                instrumental_audio_url: null,
            }));
            setItems((prev) => prev.filter((item) => item.status !== 'processing'));

            // Aviso de duração (> ~6 min — REGRAS §7 do módulo)
            if (data.long_duration) {
                await appConfirm(t('long_duration_confirm'), {confirmLabel: t('continue')});
            }

            // Pergunta do fluxo do dono: "Extrair vocal da música?"
            const extract = await appConfirm(t('extract_question'), {confirmLabel: t('extract_now')});
            if (extract) {
                await startExtraction();
            }
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        } finally {
            setUploading(false);
            if (fileInputRef.current) fileInputRef.current.value = '';
        }
    };

    const startExtraction = async () => {
        setExtractBusy(true);
        try {
            await axios.post(route('songs.extract', song.id));
            setAudio((prev) => ({...prev, extract_status: 'processing', extract_error: null}));
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        } finally {
            setExtractBusy(false);
        }
    };

    const changeActiveAudio = async (source: string) => {
        try {
            await axios.patch(route('songs.active-audio', song.id), {source});
            setAudio((prev) => ({...prev, active_audio_source: source}));
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        }
    };

    /*
     |------------------------------------------------------------------
     | S2 — grade de letra
     |------------------------------------------------------------------
     */

    const markGridDirty = () => setGridDirty(true);

    const addLine = () => {
        setGrid((prev) => [...prev, {id: -Date.now(), position: prev.length + 1, romaji: '', lyrics_pt: '', section_tag: null}]);
        markGridDirty();
    };

    const duplicateLine = (index: number) => {
        setGrid((prev) => {
            const copy = {...prev[index], id: -Date.now()};
            return [...prev.slice(0, index + 1), copy, ...prev.slice(index + 1)];
        });
        markGridDirty();
    };

    const removeLine = (index: number) => {
        setGrid((prev) => prev.filter((_, i) => i !== index));
        markGridDirty();
    };

    const updateLine = (index: number, patch: Partial<LineEntry>) => {
        setGrid((prev) => prev.map((line, i) => (i === index ? {...line, ...patch} : line)));
        markGridDirty();
    };

    const moveLine = (from: number, to: number) => {
        setGrid((prev) => arrayMove(prev, from, to));
        markGridDirty();
    };

    const saveGrid = async () => {
        setSavingGrid(true);
        try {
            const {data} = await axios.put(route('songs.lines.update', song.id), {
                lines: grid.map((line) => ({
                    romaji: line.romaji ?? '',
                    lyrics_pt: line.lyrics_pt,
                    section_tag: line.section_tag,
                })),
            });
            setGrid(data.lines);
            setGridDirty(false);
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        } finally {
            setSavingGrid(false);
        }
    };

    // Autosave leve da grade (30 s quando há alterações não salvas)
    useEffect(() => {
        if (!gridDirty) return;
        const timer = window.setInterval(() => {
            void saveGrid();
        }, 30000);
        return () => window.clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [gridDirty, grid]);

    const togglePreview = async () => {
        if (previewOpen) {
            setPreviewOpen(false);
            return;
        }
        try {
            const {data} = await axios.get(route('songs.lyrics-preview', song.id));
            setPreviewText(data.text);
            setPreviewOpen(true);
        } catch {
            void appAlert(t('update_error'), {danger: true});
        }
    };

    /*
     |------------------------------------------------------------------
     | S4 — partitura
     |------------------------------------------------------------------
     */

    const loadScore = async () => {
        try {
            const {data} = await axios.get(route('songs.score.show', song.id));
            if (data.abc) {
                setScoreAbc(data.abc);
                setScoreLines(String(data.abc).split('\n').map((text: string) => ({
                    text,
                    editable: text.trimStart().startsWith('w:'),
                })));
                setScoreDirty(false);
            }
        } catch {
            void appAlert(t('update_error'), {danger: true});
        }
    };

    const generateScore = async () => {
        try {
            await axios.post(route('songs.score.store', song.id));
            setScoreStatus('processing');
            setScoreAbc(null);
            setScoreLines(null);
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        }
    };

    const updateScoreLine = (index: number, value: string) => {
        setScoreLines((prev) => prev
            ? prev.map((line, i) => (i === index ? {...line, text: value} : line))
            : prev);
        setScoreDirty(true);
    };

    const saveScore = async () => {
        if (!scoreLines) return;
        setSavingScore(true);
        try {
            await axios.put(route('songs.score.lyrics', song.id), {
                abc: scoreLines.map((line) => line.text).join('\n'),
            });
            setScoreDirty(false);
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        } finally {
            setSavingScore(false);
        }
    };

    /*
     |------------------------------------------------------------------
     | S3 — geração YuE2
     |------------------------------------------------------------------
     */

    const savePreset = async () => {
        if (!presetName.trim()) return;
        try {
            const {data} = await axios.post(route('songs.style-presets.store'), {
                name: presetName.trim(),
                style,
            });
            setPresets((prev) => ({...prev, saved: data.presets}));
            setPresetNameOpen(false);
            setPresetName('');
        } catch {
            void appAlert(t('update_error'), {danger: true});
        }
    };

    const deletePreset = async (index: number) => {
        try {
            const {data} = await axios.delete(route('songs.style-presets.destroy', index));
            setPresets((prev) => ({...prev, saved: data.presets}));
        } catch {
            void appAlert(t('update_error'), {danger: true});
        }
    };

    const generateCover = async () => {
        if (!style.trim()) {
            void appAlert(t('style_required'), {danger: true});
            return;
        }

        try {
            const {data} = await axios.post(route('songs.generations.store', song.id), {
                params: {style, seed, mode, use_score: useScore, ...knobs},
            });
            const id = data.generation;
            setItems((prev) => [{
                id,
                engine: 'yue2',
                status: 'pending',
                name: null,
                duration_seconds: null,
                is_favorite: false,
                similarity: null,
                audio_url: null,
                created_at: new Date().toISOString(),
            }, ...prev]);
            setTracking({id, engine: 'yue2', steps: YUE2_STEPS});
            setTrackingStatus({status: 'pending', stage: null, error: null});
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        }
    };

    /*
     |------------------------------------------------------------------
     | S7 — voz do sistema canta
     |------------------------------------------------------------------
     */

    const singWithSystemVoice = async () => {
        const payload: Record<string, unknown> = {
            sts_engine: stsEngine,
            knobs: stsKnobs,
            vocal_volume: vocalVolume,
            instrumental_volume: instrumentalVolume,
        };
        if (voiceKind === 'local') {
            if (!voiceId) {
                void appAlert(t('choose_voice_first'), {danger: true});
                return;
            }
            payload.voice_id = voiceId;
        } else {
            payload.reference_voice_id = voiceId;
        }

        try {
            const {data} = await axios.post(route('songs.sing', song.id), payload);
            const id = data.generation;
            setItems((prev) => [{
                id,
                engine: 'system_voice',
                status: 'pending',
                name: null,
                duration_seconds: null,
                is_favorite: false,
                similarity: null,
                audio_url: null,
                created_at: new Date().toISOString(),
            }, ...prev]);
            setTracking({id, engine: 'system_voice', steps: SYSTEM_STEPS});
            setTrackingStatus({status: 'pending', stage: null, error: null});
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? t('update_error')
                : t('update_error');
            void appAlert(String(message), {danger: true});
        }
    };

    /*
     |------------------------------------------------------------------
     | Coluna de resultados
     |------------------------------------------------------------------
     */

    const toggleFavorite = async (generation: GenerationEntry) => {
        setBusyGenerationId(generation.id);
        try {
            await axios.patch(route('song-generations.update', generation.id), {
                is_favorite: !generation.is_favorite,
            });
            setItems((prev) => prev
                .map((item) => (item.id === generation.id ? {...item, is_favorite: !item.is_favorite} : item))
                .sort((a, b) => Number(b.is_favorite) - Number(a.is_favorite)));
        } catch {
            void appAlert(t('update_error'), {danger: true});
        } finally {
            setBusyGenerationId(null);
        }
    };

    const deleteGeneration = async (generation: GenerationEntry) => {
        const confirmed = await appConfirm(t('results_delete_confirm'), {danger: true});
        if (!confirmed) return;

        setBusyGenerationId(generation.id);
        try {
            await axios.delete(route('song-generations.destroy', generation.id));
            if (playingId === generation.id) {
                audioRef?.pause();
                setPlayingId(null);
            }
            setItems((prev) => prev.filter((item) => item.id !== generation.id));
        } catch {
            void appAlert(t('update_error'), {danger: true});
        } finally {
            setBusyGenerationId(null);
        }
    };

    /*
     |------------------------------------------------------------------
     | Drag-and-drop da grade (dnd-kit vertical)
     |------------------------------------------------------------------
     */

    const sensors = useSensors(
        useSensor(PointerSensor, {activationConstraint: {distance: 5}}),
        useSensor(KeyboardSensor, {coordinateGetter: sortableKeyboardCoordinates}),
    );

    const handleDragEnd = (event: DragEndEvent) => {
        const {active, over} = event;
        if (!over || active.id === over.id) return;
        const from = grid.findIndex((line) => String(line.id) === String(active.id));
        const to = grid.findIndex((line) => String(line.id) === String(over.id));
        if (from === -1 || to === -1) return;
        moveLine(from, to);
    };

    const voiceOptions: AvatarSelectOption[] = voiceKind === 'local'
        ? singingOptions.voices.map((voice) => ({value: voice.id, label: voice.name, avatarUrl: voice.avatar_url}))
        : singingOptions.reference_voices.map((voice) => ({value: voice.id, label: voice.name, avatarUrl: voice.avatar_url}));

    const processingGeneration = tracking !== null;
    const trackingStageIndex = tracking && trackingStatus
        ? tracking.steps.indexOf(trackingStatus.stage ?? '')
        : -1;

    return (
        <AppLayout title={song.name}>
            <Head title={song.name}/>

            <div className="mb-6">
                <p className="text-xs text-gray-500">
                    <a href={route('projects.show', song.project.id)} className="transition hover:text-sky-400">
                        {song.project.name}
                    </a>
                    <span className="mx-1.5 text-gray-600">›</span>
                    <span className="text-gray-300">{song.name}</span>
                </p>
                <div className="mt-1 flex items-center gap-2">
                    <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                        <Music size={20} className="text-sky-400"/>
                        {renaming ? (
                            <form onSubmit={submitRename} className="flex items-center gap-2">
                                <input
                                    type="text"
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    autoFocus
                                    maxLength={255}
                                    className="w-64 rounded-md border border-white/10 bg-gray-900 px-2 py-1 text-sm text-white focus:border-sky-400 focus:outline-none"
                                />
                                <button
                                    type="submit"
                                    disabled={savingName}
                                    className="rounded-md border border-white/10 px-2 py-1 text-gray-300 transition hover:bg-white/5 hover:text-white disabled:opacity-40"
                                    title={t('save')}
                                >
                                    {savingName ? <Loader2 size={12} className="animate-spin"/> : <Check size={12}/>}
                                </button>
                            </form>
                        ) : song.name}
                    </h2>
                    {!renaming && (
                        <button
                            type="button"
                            onClick={() => {
                                setName(song.name);
                                setRenaming(true);
                            }}
                            className="rounded-md p-1.5 text-gray-500 transition hover:bg-white/10 hover:text-white"
                            title={t('rename')}
                        >
                            <Pencil size={13}/>
                        </button>
                    )}
                </div>
            </div>

            <div className="flex items-start gap-5">
                {/* Regiões principais */}
                <div className="flex min-w-0 flex-1 flex-col gap-5">
                    {/*
                     | S1 — Áudio
                     */}
                    <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                        <h3 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-300">
                            <Upload size={14} className="text-sky-400"/>
                            {t('region_audio')}
                        </h3>

                        <div className="mt-3 flex flex-wrap items-center gap-3">
                            <input
                                ref={fileInputRef}
                                type="file"
                                accept=".mp3,.wav,.flac,.m4a,.ogg,audio/*"
                                className="hidden"
                                onChange={(e) => {
                                    const file = e.target.files?.[0];
                                    if (file) void handleUpload(file);
                                }}
                            />
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                disabled={uploading}
                                className="flex items-center gap-2 rounded-md border border-dashed border-white/20 px-4 py-2 text-sm text-gray-300 transition hover:border-sky-500/50 hover:text-sky-300 disabled:opacity-40"
                            >
                                {uploading ? <Loader2 size={14} className="animate-spin"/> : <Upload size={14}/>}
                                {audio.original_audio_url ? t('audio_replace') : t('audio_upload')}
                            </button>

                            {audio.original_duration_seconds != null && (
                                <span className="text-xs text-gray-500">
                                    {t('audio_duration')}: {Math.floor(audio.original_duration_seconds / 60)}:
                                    {String(Math.round(audio.original_duration_seconds % 60)).padStart(2, '0')}
                                </span>
                            )}

                            {audio.active_audio_url && (
                                <audio controls src={audio.active_audio_url} className="h-9 max-w-full"/>
                            )}

                            {audio.extract_status === 'processing' && (
                                <span className="flex items-center gap-2 text-xs text-amber-300">
                                    <Loader2 size={12} className="animate-spin"/>
                                    {t('status_extract_processing')}
                                </span>
                            )}
                            {audio.extract_status === 'ready' && (
                                <span className="flex items-center gap-2 text-xs text-emerald-400">
                                    <Check size={12}/>
                                    {t('status_extract_ready')}
                                </span>
                            )}
                            {audio.extract_status === 'failed' && (
                                <span className="text-xs text-red-400">{t('status_extract_failed')}</span>
                            )}
                        </div>

                        <div className="mt-3 flex flex-wrap items-center gap-3">
                            {/* Radio Áudio ativo (usado na partitura/geração) */}
                            <label className="flex items-center gap-2 text-xs text-gray-300">
                                <input
                                    type="radio"
                                    name="active-audio"
                                    checked={audio.active_audio_source === 'original'}
                                    onChange={() => void changeActiveAudio('original')}
                                    className="h-3.5 w-3.5 accent-sky-500"
                                />
                                {t('active_original')}
                            </label>
                            <label className={`flex items-center gap-2 text-xs ${
                                audio.extract_status === 'ready' ? 'text-gray-300' : 'text-gray-600'
                            }`}>
                                <input
                                    type="radio"
                                    name="active-audio"
                                    disabled={audio.extract_status !== 'ready'}
                                    checked={audio.active_audio_source === 'vocal'}
                                    onChange={() => void changeActiveAudio('vocal')}
                                    className="h-3.5 w-3.5 accent-sky-500"
                                />
                                {t('active_vocal')}
                            </label>
                            {audio.extract_status === 'ready' && (
                                <button
                                    type="button"
                                    onClick={() => void startExtraction()}
                                    disabled={extractBusy}
                                    className="rounded-md border border-white/10 px-2.5 py-1 text-[11px] text-gray-400 transition hover:text-white disabled:opacity-40"
                                >
                                    {t('audio_reextract')}
                                </button>
                            )}
                        </div>
                    </section>

                    {/*
                     | S2 — Grade de letra
                     */}
                    <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-300">
                                <FileMusic size={14} className="text-sky-400"/>
                                {t('region_lyrics')}
                                {gridDirty && <span className="text-[10px] normal-case text-amber-400">●</span>}
                            </h3>
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => void togglePreview()}
                                    className="rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-400 transition hover:text-white"
                                >
                                    {t('lyrics_preview')}
                                </button>
                                <button
                                    type="button"
                                    onClick={addLine}
                                    className="flex items-center gap-1.5 rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-300 transition hover:border-sky-500/50 hover:text-sky-300"
                                >
                                    <Plus size={12}/>
                                    {t('lyrics_add_line')}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => void saveGrid()}
                                    disabled={savingGrid || !gridDirty}
                                    className="flex items-center gap-1.5 rounded-md bg-sky-500 px-2.5 py-1.5 text-[11px] font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    {savingGrid ? <Loader2 size={12} className="animate-spin"/> : <Save size={12}/>}
                                    {t('lyrics_save')}
                                </button>
                            </div>
                        </div>

                        <div className="mt-3">
                            {grid.length === 0 ? (
                                <p className="rounded-lg border border-dashed border-white/10 px-3 py-5 text-center text-xs text-gray-600">
                                    {t('lyrics_empty_hint')}
                                </p>
                            ) : (
                                <>
                                    <div className="mb-1 flex items-center gap-2 px-1 text-[10px] uppercase tracking-wide text-gray-600">
                                        <span className="w-5 shrink-0"/>
                                        <span className="w-32 shrink-0">{t('lyrics_section')}</span>
                                        <span className="flex-1">{t('lyrics_romaji')}</span>
                                        <span className="flex-1">{t('lyrics_pt')}</span>
                                        <span className="w-[72px] shrink-0"/>
                                    </div>
                                    <DndContext
                                        sensors={sensors}
                                        collisionDetection={closestCenter}
                                        onDragEnd={handleDragEnd}
                                    >
                                        <SortableContext
                                            items={grid.map((line) => String(line.id))}
                                            strategy={verticalListSortingStrategy}
                                        >
                                            <ul className="space-y-1.5">
                                                {grid.map((line, index) => (
                                                    <LyricRow
                                                        key={String(line.id)}
                                                        line={line}
                                                        index={index}
                                                        total={grid.length}
                                                        t={t}
                                                        onUpdate={(patch) => updateLine(index, patch)}
                                                        onDuplicate={() => duplicateLine(index)}
                                                        onRemove={() => removeLine(index)}
                                                        onMoveUp={() => moveLine(index, index - 1)}
                                                        onMoveDown={() => moveLine(index, index + 1)}
                                                    />
                                                ))}
                                            </ul>
                                        </SortableContext>
                                    </DndContext>
                                </>
                            )}
                        </div>

                        {previewOpen && previewText !== null && (
                            <pre className="mt-3 max-h-64 overflow-auto whitespace-pre-wrap rounded-lg border border-white/10 bg-gray-950/60 px-3 py-2 font-mono text-[11px] leading-relaxed text-gray-300">
                                {previewText}
                            </pre>
                        )}
                    </section>

                    {/*
                     | S4 — Partitura ABC
                     */}
                    <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-300">
                                <Music2 size={14} className="text-sky-400"/>
                                {t('region_score')}
                                {scoreStatus === 'ready' && (
                                    <span className="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-normal normal-case text-emerald-300">
                                        {t('score_ready')}
                                    </span>
                                )}
                            </h3>
                            <div className="flex flex-wrap items-center gap-2">
                                {scoreStatus !== 'ready' ? (
                                    <button
                                        type="button"
                                        onClick={() => void generateScore()}
                                        disabled={scoreStatus === 'processing' || !audio.active_audio_url}
                                        className="flex items-center gap-1.5 rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-300 transition hover:border-sky-500/50 hover:text-sky-300 disabled:opacity-40"
                                    >
                                        {scoreStatus === 'processing'
                                            ? <Loader2 size={12} className="animate-spin"/>
                                            : <Wand2 size={12}/>}
                                        {t('score_generate')}
                                    </button>
                                ) : (
                                    <>
                                        <a
                                            href={route('songs.score.download', song.id)}
                                            className="flex items-center gap-1.5 rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-300 transition hover:border-sky-500/50 hover:text-sky-300"
                                        >
                                            <Download size={12}/>
                                            {t('score_export')}
                                        </a>
                                        <button
                                            type="button"
                                            onClick={() => void generateScore()}
                                            disabled={scoreStatus === 'processing'}
                                            className="rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-400 transition hover:text-white disabled:opacity-40"
                                        >
                                            {t('score_regenerate')}
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>

                        <p className="mt-2 text-xs text-gray-500">{t('score_hint')}</p>

                        {scoreStatus === 'processing' && (
                            <p className="mt-3 flex items-center gap-2 text-xs text-amber-300">
                                <Loader2 size={12} className="animate-spin"/>
                                {t('score_generating')}
                            </p>
                        )}
                        {scoreStatus === 'failed' && audio.extract_status !== 'processing' && (
                            <p className="mt-3 text-xs text-red-400">{t('status_extract_failed')}</p>
                        )}
                        {scoreStatus === 'ready' && scoreAbc === null && (
                            <button
                                type="button"
                                onClick={() => void loadScore()}
                                className="mt-3 rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-300 transition hover:text-white"
                            >
                                {t('score_open')}
                            </button>
                        )}

                        {scoreLines !== null && (
                            <div className="mt-3 rounded-xl border border-white/10 bg-gray-950/50">
                                <div className="flex items-center justify-between border-b border-white/10 px-3 py-2">
                                    <span className="text-[11px] uppercase tracking-wide text-gray-500">
                                        {t('score_editor_hint')}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => void saveScore()}
                                        disabled={savingScore || !scoreDirty}
                                        className="flex items-center gap-1.5 rounded-md bg-sky-500 px-2.5 py-1 text-[11px] font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                                    >
                                        {savingScore ? <Loader2 size={11} className="animate-spin"/> : <Save size={11}/>}
                                        {t('score_save_lyrics')}
                                    </button>
                                </div>
                                <div className="max-h-72 overflow-auto px-3 py-2 font-mono text-[11px] leading-relaxed">
                                    {scoreLines.map((line, index) => (
                                        line.editable ? (
                                            <div key={index} className="my-0.5 flex items-center gap-2">
                                                <span className="shrink-0 text-sky-400">w:</span>
                                                <input
                                                    type="text"
                                                    value={line.text.replace(/^\s*w:\s?/, '')}
                                                    onChange={(e) => {
                                                        const value = e.target.value;
                                                        updateScoreLine(index, `w: ${value}`);
                                                    }}
                                                    className="w-full rounded border border-sky-500/30 bg-gray-900 px-2 py-0.5 text-gray-100 focus:border-sky-400 focus:outline-none"
                                                />
                                            </div>
                                        ) : (
                                            <pre key={index} className="my-0 whitespace-pre-wrap text-gray-400">{line.text}</pre>
                                        )
                                    ))}
                                </div>
                            </div>
                        )}
                    </section>

                    {/*
                     | S3/S7 — Configurações (YuE2 × Voz do sistema)
                     */}
                    <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-300">
                                <Settings2 size={14} className="text-sky-400"/>
                                {t('region_settings')}
                            </h3>
                            {/* Alternador de motor (decisão do dono 19/11/2026) */}
                            <div className="flex overflow-hidden rounded-lg border border-white/10">
                                <button
                                    type="button"
                                    onClick={() => setEngineMode('yue2')}
                                    className={`px-3 py-1.5 text-xs font-medium transition ${
                                        engineMode === 'yue2'
                                            ? 'bg-sky-500 text-gray-950'
                                            : 'text-gray-400 hover:text-white'
                                    }`}
                                >
                                    YuE2
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setEngineMode('system_voice')}
                                    className={`px-3 py-1.5 text-xs font-medium transition ${
                                        engineMode === 'system_voice'
                                            ? 'bg-sky-500 text-gray-950'
                                            : 'text-gray-400 hover:text-white'
                                    }`}
                                >
                                    {t('engine_system_voice')}
                                </button>
                            </div>
                        </div>

                        {engineMode === 'yue2' ? (
                            <div className="mt-3 space-y-4">
                                {/* Style + presets */}
                                <div>
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <label className="text-xs font-medium uppercase tracking-wide text-gray-500">
                                            {t('style_label')}
                                        </label>
                                        <div className="flex items-center gap-2">
                                            <select
                                                value=""
                                                onChange={(e) => {
                                                    const index = Number(e.target.value);
                                                    const pool = [...presets.defaults, ...presets.saved];
                                                    const preset = pool[index];
                                                    if (preset) setStyle(preset.style);
                                                }}
                                                className="rounded-md border border-white/10 bg-gray-900 px-2 py-1 text-xs text-gray-300 focus:outline-none"
                                            >
                                                <option value="">{t('style_presets')}</option>
                                                {[...presets.defaults, ...presets.saved].map((preset, index) => (
                                                    <option key={`${preset.name}-${index}`} value={index}>
                                                        {preset.name}
                                                    </option>
                                                ))}
                                            </select>
                                            {!presetNameOpen ? (
                                                <button
                                                    type="button"
                                                    onClick={() => setPresetNameOpen(true)}
                                                    className="rounded-md border border-white/10 px-2 py-1 text-[11px] text-gray-400 transition hover:text-white"
                                                    title={t('style_save_preset')}
                                                >
                                                    +
                                                </button>
                                            ) : (
                                                <span className="flex items-center gap-1">
                                                    <input
                                                        type="text"
                                                        value={presetName}
                                                        onChange={(e) => setPresetName(e.target.value)}
                                                        placeholder={t('style_preset_name')}
                                                        maxLength={60}
                                                        className="w-28 rounded border border-white/10 bg-gray-900 px-1.5 py-1 text-[11px] text-white focus:border-sky-400 focus:outline-none"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => void savePreset()}
                                                        className="rounded border border-white/10 px-1.5 py-1 text-[11px] text-gray-300 hover:text-white"
                                                    >
                                                        <Check size={11}/>
                                                    </button>
                                                    {presets.saved.length > 0 && (
                                                        <button
                                                            type="button"
                                                            onClick={() => void deletePreset(presets.saved.length - 1)}
                                                            className="rounded border border-white/10 px-1.5 py-1 text-[11px] text-gray-400 hover:text-red-300"
                                                            title={t('style_delete_preset')}
                                                        >
                                                            <X size={11}/>
                                                        </button>
                                                    )}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                    <textarea
                                        value={style}
                                        onChange={(e) => setStyle(e.target.value)}
                                        rows={2}
                                        maxLength={2000}
                                        placeholder="powerful anime opening, pop rock"
                                        className="mt-2 w-full rounded-lg border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                                    />
                                </div>

                                {/* Seed + modo */}
                                <div className="flex flex-wrap items-center gap-3">
                                    <div>
                                        <label className="block text-xs font-medium uppercase tracking-wide text-gray-500">
                                            {t('seed_label')}
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={seed}
                                            onChange={(e) => setSeed(Math.max(0, Number(e.target.value)))}
                                            className="mt-1 w-36 rounded-lg border border-white/10 bg-gray-900 px-2 py-1.5 text-sm text-white focus:border-sky-400 focus:outline-none"
                                        />
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setSeed(Number(song.last_params?.seed ?? YUE2_DEFAULTS.seed))}
                                        className="mt-4 rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-400 transition hover:text-white"
                                    >
                                        {t('seed_keep_last')}
                                    </button>
                                    <div>
                                        <label className="block text-xs font-medium uppercase tracking-wide text-gray-500">
                                            {t('mode_label')}
                                        </label>
                                        <select
                                            value={mode}
                                            onChange={(e) => setMode(e.target.value)}
                                            className="mt-1 rounded-lg border border-white/10 bg-gray-900 px-2 py-1.5 text-sm text-white focus:border-sky-400 focus:outline-none"
                                        >
                                            <option value="melody">melody</option>
                                            <option value="full">full</option>
                                        </select>
                                    </div>
                                    {maxDuration !== null && (
                                        <p className="mt-4 text-[11px] text-gray-500">
                                            {t('max_duration')}: {Math.round(maxDuration)}s
                                        </p>
                                    )}
                                    {song.score_abc_path && (
                                        <label className="mt-4 flex items-center gap-2 text-xs text-gray-300">
                                            <input
                                                type="checkbox"
                                                checked={useScore}
                                                onChange={(e) => setUseScore(e.target.checked)}
                                                className="h-3.5 w-3.5 accent-sky-500"
                                            />
                                            {t('use_score')}
                                        </label>
                                    )}
                                </div>

                                {/* Knobs do YuE2 (defaults vencedores pré-preenchidos) */}
                                <div className="grid grid-cols-1 gap-x-6 gap-y-2 lg:grid-cols-2">
                                    {Object.entries(YUE2_RANGES).map(([key, range]) => (
                                        <div key={key}>
                                            <span className="mb-1 flex items-baseline justify-between text-xs">
                                                <span className="text-gray-400">{t(`yue2_param_${key}`)}</span>
                                                <span className="text-[10px] text-gray-600">
                                                    {t('default_value', {value: (YUE2_DEFAULTS as Record<string, number>)[key]})}
                                                </span>
                                            </span>
                                            <span className="flex items-center gap-2">
                                                <input
                                                    type="range"
                                                    value={knobs[key]}
                                                    min={range.min}
                                                    max={range.max}
                                                    step={range.step}
                                                    onChange={(e) => setKnobs((prev) => ({...prev, [key]: Number(e.target.value)}))}
                                                    className="h-1.5 flex-1 cursor-pointer accent-sky-500"
                                                />
                                                <input
                                                    type="number"
                                                    value={knobs[key]}
                                                    min={range.min}
                                                    max={range.max}
                                                    step={range.step}
                                                    onChange={(e) => {
                                                        const parsed = Number(e.target.value);
                                                        if (Number.isFinite(parsed)) {
                                                            setKnobs((prev) => ({
                                                                ...prev,
                                                                [key]: Math.min(range.max, Math.max(range.min, parsed)),
                                                            }));
                                                        }
                                                    }}
                                                    className="w-16 rounded border border-white/10 bg-gray-900 px-1.5 py-0.5 text-right text-xs text-white focus:border-sky-400 focus:outline-none"
                                                />
                                            </span>
                                        </div>
                                    ))}
                                </div>

                                <div className="flex items-center justify-end border-t border-white/10 pt-3">
                                    <button
                                        type="button"
                                        onClick={() => void generateCover()}
                                        disabled={processingGeneration}
                                        className="flex items-center gap-2 rounded-lg bg-sky-500 px-5 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                                    >
                                        <Music size={15}/>
                                        {t('generate_button')}
                                    </button>
                                </div>
                            </div>
                        ) : (
                            /* S7 — Voz do sistema canta */
                            <div className="mt-3 space-y-4">
                                {audio.extract_status !== 'ready' && (
                                    <p className="rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-300">
                                        {t('sing_stems_warning')}
                                    </p>
                                )}

                                <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                    <div>
                                        <label className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                            {t('sing_voice_kind')}
                                        </label>
                                        <select
                                            value={voiceKind}
                                            onChange={(e) => setVoiceKind(e.target.value as 'local' | 'reference')}
                                            className="w-full rounded-lg border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                                        >
                                            <option value="local">{t('sing_voice_local')}</option>
                                            <option value="reference">{t('sing_voice_reference')}</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                            {t('sing_engine')}
                                        </label>
                                        <select
                                            value={stsEngine}
                                            onChange={(e) => setStsEngine(e.target.value)}
                                            className="w-full rounded-lg border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                                        >
                                            {singingOptions.sts_engines.map((engine) => (
                                                <option key={engine.id} value={engine.id} disabled={!engine.configured}>
                                                    {engine.label}{engine.configured ? '' : t('engine_not_installed')}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </div>

                                <div>
                                    <label className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                        {t('sing_voice')}
                                    </label>
                                    <AvatarSelect
                                        value={voiceId}
                                        options={voiceOptions}
                                        onChange={(value) => setVoiceId(value === '' ? '' : Number(value))}
                                        emptyLabel={t('sing_voice_empty')}
                                    />
                                </div>

                                {activeStsEngine && (
                                    <EngineKnobs
                                        engineId={activeStsEngine.id}
                                        schema={activeStsEngine.schema}
                                        defaults={activeStsEngine.defaults}
                                        values={stsKnobs}
                                        onChange={(key, value) => setStsKnobs((prev) => ({...prev, [key]: value}))}
                                        onReset={() => activeStsEngine && setStsKnobs({...activeStsEngine.defaults})}
                                    />
                                )}

                                <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                    <div>
                                        <span className="mb-1 flex items-baseline justify-between text-xs">
                                            <span className="text-gray-400">{t('sing_vocal_volume')}</span>
                                            <span className="text-[10px] text-gray-600">{vocalVolume.toFixed(2)}</span>
                                        </span>
                                        <input
                                            type="range"
                                            value={vocalVolume}
                                            min={0}
                                            max={2}
                                            step={0.05}
                                            onChange={(e) => setVocalVolume(Number(e.target.value))}
                                            className="h-1.5 w-full cursor-pointer accent-sky-500"
                                        />
                                    </div>
                                    <div>
                                        <span className="mb-1 flex items-baseline justify-between text-xs">
                                            <span className="text-gray-400">{t('sing_instrumental_volume')}</span>
                                            <span className="text-[10px] text-gray-600">{instrumentalVolume.toFixed(2)}</span>
                                        </span>
                                        <input
                                            type="range"
                                            value={instrumentalVolume}
                                            min={0}
                                            max={2}
                                            step={0.05}
                                            onChange={(e) => setInstrumentalVolume(Number(e.target.value))}
                                            className="h-1.5 w-full cursor-pointer accent-sky-500"
                                        />
                                    </div>
                                </div>

                                <div className="flex items-center justify-end border-t border-white/10 pt-3">
                                    <button
                                        type="button"
                                        onClick={() => void singWithSystemVoice()}
                                        disabled={processingGeneration || !audio.vocal_audio_url && audio.extract_status !== 'ready'}
                                        className="flex items-center gap-2 rounded-lg bg-sky-500 px-5 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                                    >
                                        <Mic size={15}/>
                                        {t('sing_button')}
                                    </button>
                                </div>
                            </div>
                        )}
                    </section>
                </div>

                {/* Coluna de resultados à direita — um áudio por geração */}
                <aside className="w-80 shrink-0 rounded-2xl border border-white/10 bg-gray-900/50 p-4">
                    <h3 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-300">
                        <AudioLines size={14} className="text-sky-400"/>
                        {t('results_title')}
                    </h3>

                    {items.length === 0 ? (
                        <p className="mt-4 rounded-lg border border-dashed border-white/10 px-3 py-6 text-center text-xs leading-snug text-gray-600">
                            {t('results_empty')}
                        </p>
                    ) : (
                        <ul className="mt-3 flex flex-col gap-2">
                            {items.map((generation) => (
                                <li
                                    key={generation.id}
                                    className="flex items-center justify-between gap-2 rounded-lg border border-white/10 bg-gray-900/60 px-3 py-2"
                                >
                                    <div className="min-w-0">
                                        <p className="truncate text-sm text-gray-200">
                                            {generation.name ?? `#${generation.id}`}
                                            {generation.is_favorite && <Star size={11} className="ml-1 inline text-amber-400"/>}
                                        </p>
                                        <p className="truncate text-[10px] text-gray-500">
                                            {generation.engine === 'system_voice' ? t('engine_system_voice') : generation.engine}
                                            {' · '}
                                            {generation.status === 'ready'
                                                ? t('status_generation_ready')
                                                : generation.status === 'failed'
                                                    ? t('status_generation_failed')
                                                    : t('status_generation_processing')}
                                            {generation.duration_seconds ? ` · ${generation.duration_seconds.toFixed(1)}s` : ''}
                                            {generation.similarity != null ? ` · ${(generation.similarity * 100).toFixed(0)}%` : ''}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center">
                                        {generation.audio_url && (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        audioRef?.pause();
                                                        const player = new Audio(generation.audio_url as string);
                                                        player.onended = () => setPlayingId(null);
                                                        setAudioRef(player);
                                                        setPlayingId(generation.id);
                                                        void player.play();
                                                    }}
                                                    className={`rounded-full p-1.5 transition hover:bg-white/10 ${
                                                        playingId === generation.id ? 'text-sky-400' : 'text-gray-400'
                                                    }`}
                                                    title={t('results_play')}
                                                >
                                                    {playingId === generation.id
                                                        ? <Loader2 size={13} className="animate-spin"/>
                                                        : <Play size={13}/>}
                                                </button>
                                                <a
                                                    href={route('song-generations.download', generation.id)}
                                                    className="rounded-full p-1.5 text-gray-400 transition hover:bg-white/10 hover:text-white"
                                                    title={t('results_download')}
                                                >
                                                    <Download size={13}/>
                                                </a>
                                            </>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => void toggleFavorite(generation)}
                                            disabled={busyGenerationId === generation.id}
                                            className={`rounded-full p-1.5 transition hover:bg-white/10 ${
                                                generation.is_favorite ? 'text-amber-400' : 'text-gray-500 hover:text-amber-300'
                                            }`}
                                            title={generation.is_favorite ? t('results_unfavorite') : t('results_favorite')}
                                        >
                                            <Star size={13}/>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => void deleteGeneration(generation)}
                                            disabled={busyGenerationId === generation.id}
                                            className="rounded-full p-1.5 text-gray-500 transition hover:bg-red-500/10 hover:text-red-300 disabled:opacity-40"
                                            title={t('results_delete')}
                                        >
                                            {busyGenerationId === generation.id
                                                ? <Loader2 size={13} className="animate-spin"/>
                                                : <Trash2 size={13}/>}
                                        </button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </aside>
            </div>

            {/* Modal de etapas da geração (YuE2 × voz do sistema) */}
            {processingGeneration && tracking && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-950/70 px-4">
                    <div className="w-full max-w-md rounded-2xl border border-white/10 bg-gray-900 p-6">
                        <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                            <Music size={20} className="text-sky-400"/>
                            <h2 className="text-lg font-semibold text-white">{t('steps_title')}</h2>
                        </div>
                        <p className="mt-3 text-sm text-gray-500">
                            {trackingStatus?.status === 'failed'
                                ? t('steps_interrupted')
                                : t('steps_wait')}
                        </p>
                        <ol className="mt-4 space-y-3">
                            {tracking.steps.map((key, index) => {
                                const state = trackingStatus?.status === 'failed'
                                    ? 'pending'
                                    : index < trackingStageIndex
                                        ? 'done'
                                        : index === trackingStageIndex ? 'active' : 'pending';
                                return (
                                    <li key={key} className="flex items-start gap-3">
                                        <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full">
                                            {state === 'done' ? (
                                                <span className="flex h-6 w-6 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-400">
                                                    <Check size={13}/>
                                                </span>
                                            ) : state === 'active' ? (
                                                <span className="flex h-6 w-6 items-center justify-center rounded-full bg-sky-500/15 text-sky-400">
                                                    <Loader2 size={13} className="animate-spin"/>
                                                </span>
                                            ) : (
                                                <span className="flex h-6 w-6 items-center justify-center rounded-full border border-gray-700 text-[10px] text-gray-500">
                                                    {index + 1}
                                                </span>
                                            )}
                                        </span>
                                        <span className={`pt-0.5 text-sm ${state === 'pending' ? 'text-gray-500' : 'text-white'}`}>
                                            {t(`step_${key}`)}
                                        </span>
                                    </li>
                                );
                            })}
                        </ol>
                        {trackingStatus?.error && (
                            <p className="mt-4 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
                                {trackingStatus.error}
                            </p>
                        )}
                        {trackingStatus?.status === 'failed' && (
                            <div className="mt-4 flex justify-end">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setTracking(null);
                                        setTrackingStatus(null);
                                    }}
                                    className="rounded-md bg-gray-800 px-4 py-2 text-sm font-medium text-white transition hover:bg-gray-700"
                                >
                                    {t('steps_close')}
                                </button>
                            </div>
                        )}
                    </div>
                </div>
            )}
        </AppLayout>
    );
}

/**
 * Linha da grade de letra: grip (drag), tag de seção, romaji, pt-BR e
 * ações (duplicar/remover/mover). Botões up/down complementam o drag.
 */
function LyricRow({
    line,
    index,
    total,
    t,
    onUpdate,
    onDuplicate,
    onRemove,
    onMoveUp,
    onMoveDown,
}: {
    line: LineEntry;
    index: number;
    total: number;
    t: (key: string, options?: Record<string, unknown>) => string;
    onUpdate: (patch: Partial<LineEntry>) => void;
    onDuplicate: () => void;
    onRemove: () => void;
    onMoveUp: () => void;
    onMoveDown: () => void;
}) {
    const {attributes, listeners, setNodeRef, transform, transition, isDragging} = useSortable({
        id: String(line.id),
    });

    return (
        <li
            ref={setNodeRef}
            style={{transform: transform ? `translate3d(0, ${transform.y}px, 0)` : undefined, transition}}
            className={`flex items-start gap-2 rounded-lg border border-white/10 bg-gray-900/60 px-2 py-1.5 ${
                isDragging ? 'z-10 border-sky-500/50' : ''
            }`}
        >
            <button
                type="button"
                className="mt-1.5 shrink-0 cursor-grab touch-none text-gray-600 transition hover:text-gray-300 active:cursor-grabbing"
                title={t('lyrics_drag')}
                {...attributes}
                {...listeners}
            >
                <GripVertical size={14}/>
            </button>

            <select
                value={line.section_tag ?? ''}
                onChange={(e) => onUpdate({section_tag: e.target.value || null})}
                className="w-32 shrink-0 rounded border border-white/10 bg-gray-950 px-1.5 py-1 text-xs text-gray-300 focus:border-sky-400 focus:outline-none"
            >
                <option value="">—</option>
                {SECTION_TAGS.map((tag) => (
                    <option key={tag} value={tag}>[{tag}]</option>
                ))}
            </select>

            <textarea
                value={line.romaji ?? ''}
                onChange={(e) => onUpdate({romaji: e.target.value})}
                rows={1}
                placeholder="romaji"
                className="min-h-[28px] min-w-0 flex-1 resize-y rounded border border-white/10 bg-gray-950 px-2 py-1 text-xs text-gray-200 placeholder-gray-600 focus:border-sky-400 focus:outline-none"
            />

            <textarea
                value={line.lyrics_pt}
                onChange={(e) => onUpdate({lyrics_pt: e.target.value})}
                rows={1}
                placeholder="pt-BR"
                className="min-h-[28px] min-w-0 flex-1 resize-y rounded border border-white/10 bg-gray-950 px-2 py-1 text-xs text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
            />

            <span className="flex w-[72px] shrink-0 items-center justify-end gap-0.5">
                <button
                    type="button"
                    onClick={onMoveUp}
                    disabled={index === 0}
                    className="rounded p-1 text-gray-500 transition hover:bg-white/10 hover:text-white disabled:opacity-25"
                    title={t('lyrics_move_up')}
                >
                    <ChevronUp size={12}/>
                </button>
                <button
                    type="button"
                    onClick={onMoveDown}
                    disabled={index === total - 1}
                    className="rounded p-1 text-gray-500 transition hover:bg-white/10 hover:text-white disabled:opacity-25"
                    title={t('lyrics_move_down')}
                >
                    <ChevronDown size={12}/>
                </button>
                <button
                    type="button"
                    onClick={onDuplicate}
                    className="rounded p-1 text-gray-500 transition hover:bg-white/10 hover:text-white"
                    title={t('lyrics_duplicate')}
                >
                    <Copy size={12}/>
                </button>
                <button
                    type="button"
                    onClick={onRemove}
                    className="rounded p-1 text-gray-500 transition hover:bg-red-500/10 hover:text-red-300"
                    title={t('lyrics_remove')}
                >
                    <Trash2 size={12}/>
                </button>
            </span>
        </li>
    );
}
