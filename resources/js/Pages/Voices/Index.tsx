import AppLayout from '@/Layouts/AppLayout';
import VoiceCard from '@/Components/VoiceCard';
import CloneVoiceModal from '@/Components/CloneVoiceModal';
import CreateVoiceModal from '@/Components/CreateVoiceModal';
import LocalVoiceModal from '@/Components/LocalVoiceModal';
import { flagCountry, default as LanguageSelect } from '@/Components/LanguageSelect';
import { appAlert, appConfirm } from '@/Components/Dialog';
import { Head, router } from '@inertiajs/react';
import { AudioLines, ChevronLeft, ChevronRight, Download, Loader2, Mic, Pause, Pencil, Play, Search, Trash2, X } from 'lucide-react';
import { ChangeEvent, FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import axios from 'axios';

export interface FishVoice {
    _id: string;
    title: string;
    tags: string[];
    created_at: string;
    updated_at: string;
    like_count: number;
    task_count: number;
    author?: { _id: string; nickname: string; avatar: string };
    description?: string;
    cover_image?: string;
    languages?: string[];
    samples?: { title: string; text: string; task_id: string; audio: string }[];
}

export interface LocalVoiceEntry {
    id: number;
    name: string;
    description: string | null;
    avatar_url: string | null;
    reference_audio_path: string | null;
    fish_audio_voice_id: string | null;
    example_text: string | null;
    local_engine?: string | null;
    language?: string | null;
    tags?: string[];
    created_at?: string;
    updated_at?: string;
    /** Prévia do ElevenLabs (binding) — funciona como amostra do card. */
    preview_url?: string | null;
    capabilities: { fish: boolean; local: boolean; sts: boolean; fish_voice_id: string | null };
    /** Engines em que a voz está disponível (binding pronto) — Editor. */
    engines?: string[];
}

interface ReferenceVoiceEntry {
    id: number;
    name: string;
    language?: string | null;
    avatar_url: string | null;
    audio_url: string;
}

interface Props {
    result: {
        items: FishVoice[];
        total: number;
        has_more: boolean;
    };
    filters: {
        search: string | null;
        sort_by: string | null;
        language: string | null;
        page_number: number | null;
    };
    error: string | null;
    onlyMine?: boolean;
    localVoices?: LocalVoiceEntry[];
    localEngines?: { id: string; label: string }[];
    fishAudioConfigured?: boolean;
}

function availableYears(items: FishVoice[]): number[] {
    const years = new Set<number>();
    for (const voice of items) {
        if (voice.created_at) years.add(new Date(voice.created_at).getFullYear());
    }
    return [...years].sort((a, b) => b - a);
}

export default function VoicesIndex({ result, filters, error, onlyMine, localVoices = [], localEngines = [], fishAudioConfigured = true }: Props) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(filters.search ?? '');
    const [sortBy, setSortBy] = useState(filters.sort_by ?? 'score');
    const [language, setLanguage] = useState(filters.language ?? '');
    const [year, setYear] = useState('');
    const [tag, setTag] = useState('');
    const [cloneOpen, setCloneOpen] = useState(false);
    const [createOpen, setCreateOpen] = useState(false);
    const [localOpen, setLocalOpen] = useState(false);
    const pageNumber = Number(filters.page_number ?? 1);
    const [playingId, setPlayingId] = useState<string | null>(null);
    const audioRef = useRef<HTMLAudioElement | null>(null);
    const firstRender = useRef(true);
    const routeName = onlyMine ? 'voices.mine' : 'voices.index';

    // Aba ativa (vozes geradas × vozes de referência) e filtro por motor
    const [tab, setTab] = useState<'generated' | 'references'>('generated');
    const [engineFilter, setEngineFilter] = useState('');
    const [engineOptions, setEngineOptions] = useState<{ id: string; label: string; kind: string }[]>([]);
    const [referenceVoices, setReferenceVoices] = useState<ReferenceVoiceEntry[] | null>(null);
    const [referencesLoading, setReferencesLoading] = useState(false);
    const [playingRefId, setPlayingRefId] = useState<number | null>(null);
    const refAudioRef = useRef<HTMLAudioElement | null>(null);

    // Menu de contexto (Editar/Excluir) das vozes de referência
    const [refMenu, setRefMenu] = useState<{ x: number; y: number; voice: ReferenceVoiceEntry } | null>(null);
    const [editingRef, setEditingRef] = useState<ReferenceVoiceEntry | null>(null);
    const [refForm, setRefForm] = useState({ name: '', language: '' });
    const [refSaving, setRefSaving] = useState(false);
    const [refError, setRefError] = useState<string | null>(null);

    // Motores do sistema para o filtro (mesma fonte da tela TTS)
    useEffect(() => {
        axios
            .get(route('tts.engines'))
            .then(({ data }) => setEngineOptions((data.engines ?? []).map((engine: { id: string; label: string; kind: string }) => ({
                id: engine.id,
                label: engine.label,
                kind: engine.kind,
            }))))
            .catch(() => setEngineOptions([]));
    }, []);

    // Vozes de referência carregadas sob demanda (aba própria)
    useEffect(() => {
        if (tab !== 'references' || referenceVoices !== null || referencesLoading) return;

        setReferencesLoading(true);
        axios
            .get(route('referenceVoices.all'))
            .then(({ data }) => setReferenceVoices(data.voices ?? []))
            .catch(() => setReferenceVoices([]))
            .finally(() => setReferencesLoading(false));
    }, [tab, referenceVoices, referencesLoading]);

    // Fecha o menu de contexto da referência em clique/scroll fora dele
    useEffect(() => {
        if (!refMenu) return;
        const close = () => setRefMenu(null);
        window.addEventListener('click', close);
        window.addEventListener('scroll', close, true);
        return () => {
            window.removeEventListener('click', close);
            window.removeEventListener('scroll', close, true);
        };
    }, [refMenu]);

    /** Salva a edição da voz de referência (nome + idioma/bandeira). */
    const submitRefEdit = async () => {
        if (refSaving || !editingRef || refForm.name.trim() === '') return;
        setRefSaving(true);
        setRefError(null);
        try {
            const { data } = await axios.patch(route('referenceVoices.update', editingRef.id), {
                name: refForm.name.trim(),
                language: refForm.language,
            });
            setReferenceVoices((prev) => (prev ?? []).map((voice) =>
                voice.id === editingRef.id
                    ? { ...voice, name: data.voice.name, language: data.voice.language }
                    : voice,
            ));
            setEditingRef(null);
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            const firstError = response?.errors ? Object.values(response.errors)[0]?.[0] : undefined;
            setRefError(firstError ?? response?.message ?? t('voices.reference_update_error'));
        } finally {
            setRefSaving(false);
        }
    };

    /** Exclui a voz de referência (áudio + registro). */
    const deleteRefVoice = async (voice: ReferenceVoiceEntry) => {
        const confirmed = await appConfirm(t('voices.reference_delete_confirm', { name: voice.name }), {danger: true, confirmLabel: t('voices.reference_delete_button')});
        if (!confirmed) return;
        try {
            await axios.delete(route('referenceVoices.destroy', voice.id));
            if (playingRefId === voice.id) {
                refAudioRef.current?.pause();
                setPlayingRefId(null);
            }
            setReferenceVoices((prev) => (prev ?? []).filter((item) => item.id !== voice.id));
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            await appAlert(data?.message ?? t('voices.reference_update_error'), {danger: true});
        }
    };

    // Ids Fish das vozes do usuário: marca os cards do catálogo como "meus"
    const mineFishIds = useMemo(
        () => new Set(localVoices.map((voice) => voice.fish_audio_voice_id).filter(Boolean) as string[]),
        [localVoices],
    );

    // Filtro por motor: as vozes locais sabem seus motores; o catálogo do
    // Fish Audio só tem o próprio fish
    const filteredLocalVoices = useMemo(
        () => (engineFilter === '' ? localVoices : localVoices.filter((voice) => voice.engines?.includes(engineFilter))),
        [localVoices, engineFilter],
    );

    /**
     * Vozes locais (locais/ElevenLabs/clonadas, tabela voices) como cards da
     * lista — mesmos campos do catálogo Fish (bandeira de idioma inclusa).
     * Aparecem apenas na visão "Minhas Vozes".
     */
    const fishLanguagesById = useMemo(() => {
        const map = new Map<string, string[]>();
        for (const voice of result.items) {
            if (voice._id && voice.languages?.length) map.set(voice._id, voice.languages);
        }

        return map;
    }, [result.items]);

    const localCardData = useMemo(() => {
        const term = search.trim().toLowerCase();

        return filteredLocalVoices
            .filter((voice) => term === '' || voice.name.toLowerCase().includes(term))
            .map((entry) => {
                const sampleUrl = entry.reference_audio_path
                    ? `/storage/${entry.reference_audio_path}`
                    : entry.preview_url ?? null;

                const card: FishVoice = {
                    _id: `local-${entry.id}`,
                    title: entry.name,
                    tags: entry.tags ?? [],
                    created_at: entry.created_at ?? new Date().toISOString(),
                    updated_at: entry.updated_at ?? entry.created_at ?? '',
                    like_count: 0,
                    task_count: 0,
                    description: entry.description ?? undefined,
                    cover_image: entry.avatar_url ?? undefined,
                    // Idioma próprio da voz; sem ele, o informado pelo Fish
                    languages: entry.language
                        ? [entry.language]
                        : fishLanguagesById.get(entry.fish_audio_voice_id ?? ''),
                    samples: sampleUrl ? [{ title: '', text: '', task_id: '', audio: sampleUrl }] : undefined,
                };

                return { card, entry };
            });
    }, [filteredLocalVoices, search, fishLanguagesById]);

    // Filtro "Vozes Locais": apenas as vozes com clipe de referência local
    // (mesmo critério do backup) — vozes cloud-only (adotadas sem clipe,
    // importadas do ElevenLabs sem referência) não são locais e ficam fora
    const localOnlyCards = useMemo(
        () => localCardData.filter(({entry}) => entry.reference_audio_path !== null),
        [localCardData],
    );

    /** De onde vem o áudio do "Gerar voz de referência" de cada voz local. */
    const referenceSourceOf = (voice: LocalVoiceEntry) =>
        voice.fish_audio_voice_id
            ? ({ kind: 'fish', fishVoiceId: voice.fish_audio_voice_id } as const)
            : voice.preview_url
                ? ({ kind: 'elevenlabs', voiceId: voice.id } as const)
                : voice.reference_audio_path
                    ? ({ kind: 'local', voiceId: voice.id } as const)
                    : undefined;

    // Amostras Fish resolvidas sob demanda (vozes do usuário sem clipe local)
    const fishSampleCache = useRef(new Map<string, string | null>());

    const resolveFishSample = async (fishVoiceId: string): Promise<string | null> => {
        if (fishSampleCache.current.has(fishVoiceId)) {
            return fishSampleCache.current.get(fishVoiceId) ?? null;
        }
        try {
            const { data } = await axios.get(route('voices.sample', fishVoiceId));
            const url = data?.url ?? null;
            fishSampleCache.current.set(fishVoiceId, url);

            return url;
        } catch {
            fishSampleCache.current.set(fishVoiceId, null);

            return null;
        }
    };

    /** URL de áudio de um card local: amostra direta ou amostra Fish lazy. */
    const resolveLocalAudio = async (entry: LocalVoiceEntry): Promise<string | null> => {
        if (entry.reference_audio_path) return `/storage/${entry.reference_audio_path}`;
        if (entry.preview_url) return entry.preview_url;
        if (entry.fish_audio_voice_id) return resolveFishSample(entry.fish_audio_voice_id);

        return null;
    };

    /** Play de um card local (amostra direta ou resolvida do Fish). */
    const playLocalCard = async (entry: LocalVoiceEntry, cardId: string) => {
        const resolved = await resolveLocalAudio(entry);
        if (!resolved) {
            await appAlert(t('voices.no_sample'));
            return;
        }
        audioRef.current?.pause();
        const audio = new Audio(resolved);
        audio.onended = () => setPlayingId(null);
        audioRef.current = audio;
        audio.play().catch(() => setPlayingId(null));
        setPlayingId(cardId);
    };

    /** Download de um card local (amostra direta ou resolvida do Fish). */
    const downloadLocalCard = async (entry: LocalVoiceEntry) => {
        const resolved = await resolveLocalAudio(entry);
        if (!resolved) {
            await appAlert(t('voices.no_sample'));
            return;
        }
        try {
            const response = await fetch(
                route('voices.sample.download', {
                    url: resolved,
                    name: entry.name,
                    t: Date.now(),
                }),
            );
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const blob = await response.blob();
            const blobUrl = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = blobUrl;
            link.download = `${entry.name.replace(/[\\/:*?"<>|]/g, '')}.mp3`;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(blobUrl);
        } catch {
            window.location.href = resolved;
        }
    };

    const toggleReferencePlay = (voice: ReferenceVoiceEntry) => {
        if (playingRefId === voice.id) {
            refAudioRef.current?.pause();
            setPlayingRefId(null);
            return;
        }
        refAudioRef.current?.pause();
        const audio = new Audio(voice.audio_url);
        audio.onended = () => setPlayingRefId(null);
        refAudioRef.current = audio;
        setPlayingRefId(voice.id);
        audio.play().catch(() => setPlayingRefId(null));
    };

    const downloadReference = (voice: ReferenceVoiceEntry) => {
        const link = document.createElement('a');
        link.href = voice.audio_url;
        link.download = `${voice.name.replace(/[\\/:*?"<>|]/g, '')}${voice.audio_url.slice(voice.audio_url.lastIndexOf('.'))}`;
        document.body.appendChild(link);
        link.click();
        link.remove();
    };

    const sortOptions = [
        { value: 'score', label: t('voices.sort_relevant') },
        { value: 'created_at', label: t('voices.sort_recent') },
        { value: 'like_count', label: t('voices.sort_likes') },
        { value: 'task_count', label: t('voices.sort_usage') },
    ];
    const languages = [
        { value: 'pt', label: t('voices.lang_pt') },
        { value: 'en', label: t('voices.lang_en') },
        { value: 'es', label: t('voices.lang_es') },
        { value: 'ja', label: t('voices.lang_ja') },
        { value: 'zh', label: t('voices.lang_zh') },
    ];

    const listRoute = (extra: Record<string, unknown> = {}) => route(routeName, {
        search: search || undefined,
        sort_by: onlyMine ? undefined : sortBy,
        language: onlyMine ? undefined : language,
        page_number: 1,
        ...extra,
    });

    // debounce: recarrega ao mudar filtros
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }

        const timeout = setTimeout(() => {
            router.get(
                listRoute(),
                { preserveState: true, only: ['result', 'filters', 'error'] },
            );
        }, 400);

        return () => clearTimeout(timeout);
    }, [search, sortBy, language]);

    const goToPage = (page: number) => {
        router.get(
            listRoute({ page_number: page }),
            { preserveState: true, only: ['result', 'filters', 'error'] },
        );
    };

    const clearFilters = () => {
        setSearch('');
        setSortBy('score');
        setLanguage('');
        setEngineFilter('');
    };

    const hasFilters = search !== '' || sortBy !== 'score' || language !== '' || engineFilter !== '';

    const toggleOnlyMine = () => {
        router.get(
            route(onlyMine ? 'voices.index' : 'voices.mine'),
            {
                search: search || undefined,
                sort_by: onlyMine ? undefined : sortBy,
                language: onlyMine ? undefined : language,
                page_number: 1,
            },
            { preserveState: true, only: ['result', 'filters', 'error', 'onlyMine'] },
        );
    };

    const onSearchSubmit = (e: FormEvent) => e.preventDefault();

    // ---- Backup / Restauração das vozes locais (regra do dono, 05/11/2026) ----
    // Visíveis apenas no filtro de vozes locais
    const [localOnly, setLocalOnly] = useState(false);
    const restoreInputRef = useRef<HTMLInputElement>(null);
    const [restoring, setRestoring] = useState(false);

    const handleBackupVoices = () => {
        // Download direto do ZIP (a rota exige sessão — cookie resolve)
        window.location.href = route('voices.backupLocal');
    };

    const handleRestoreSelected = async (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file || restoring) return;

        setRestoring(true);
        try {
            const form = new FormData();
            form.append('backup', file);
            const { data } = await axios.post(route('voices.restoreLocal'), form, {
                headers: { Accept: 'application/json' },
            });
            await appAlert(data?.message ?? t('voices.restore_done'), {success: true});
            window.location.reload();
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message
                : undefined;
            await appAlert(message ?? t('voices.restore_failed'), {danger: true});
        } finally {
            setRestoring(false);
        }
    };

    const voicesWithSample = result.items.filter(
        (voice) => voice.samples?.[0]?.audio || voice.samples?.[0]?.task_id,
    );
    const filteredByTag = tag
        ? voicesWithSample.filter((voice) => voice.tags?.includes(tag))
        : voicesWithSample;
    const filteredByYear = year
        ? filteredByTag.filter(
              (voice) => new Date(voice.created_at).getFullYear() === Number(year),
          )
        : filteredByTag;
    // O catálogo do Fish Audio só gera no próprio fish: qualquer outro motor
    // no filtro deixa o catálogo vazio (as locais/ElevenLabs continuam).
    // Vozes que já têm card local (mineFishIds) não duplicam o catálogo.
    const visibleVoices = (engineFilter === '' || engineFilter === 'fish'
        ? filteredByYear
        : []
    ).filter((voice) => !mineFishIds.has(voice._id));
    const years = availableYears(voicesWithSample);
    const availableTags = [...new Set(voicesWithSample.flatMap((voice) => voice.tags ?? []))]
        .filter((item) => item)
        .sort();

    const togglePlay = (voice: FishVoice) => {
        const sample = voice.samples?.[0];
        if (!sample) return;

        const url = sample.audio || `https://platform.r2.fish.audio/task/${sample.task_id}.mp3`;

        if (playingId === voice._id) {
            audioRef.current?.pause();
            setPlayingId(null);
            return;
        }

        audioRef.current?.pause();
        const audio = new Audio(url);
        audio.onended = () => setPlayingId(null);
        audioRef.current = audio;
        audio.play().catch(() => setPlayingId(null));
        setPlayingId(voice._id);
    };

    return (
        <AppLayout title={t('voices.title')}>
            <Head title={t('voices.title')} />

            {/* Filtros (linha 1) e ações (linha 2) */}
            <div id="voices-filters" className="mb-6 space-y-3">
                <div className="flex flex-wrap items-center gap-3">
                    <form onSubmit={onSearchSubmit} className="relative min-w-[240px] flex-1 max-w-xl">
                        <Search
                            size={16}
                            className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"
                        />
                        <input
                            id="voices-search-input"
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={t('voices.search_placeholder')}
                            autoComplete="off"
                            className="block w-full rounded-md border-gray-700 bg-gray-900 py-2 pl-9 pr-3 text-sm text-white shadow-sm placeholder:text-gray-500 focus:border-sky-500 focus:ring-sky-500"
                        />
                    </form>

                    {!onlyMine && (
                        <select
                            id="voices-language-select"
                            value={language}
                            onChange={(e) => setLanguage(e.target.value)}
                            className="rounded-md border-gray-700 bg-gray-900 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                        >
                            <option value="">{t('voices.all_languages')}</option>
                            {languages.map((lang) => (
                                <option key={lang.value} value={lang.value}>
                                    {lang.label}
                                </option>
                            ))}
                        </select>
                    )}

                    {!onlyMine && (
                        <select
                            id="voices-sort-select"
                            value={sortBy}
                            onChange={(e) => setSortBy(e.target.value)}
                            className="rounded-md border-gray-700 bg-gray-900 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                        >
                            {sortOptions.map((opt) => (
                                <option key={opt.value} value={opt.value}>
                                    {opt.label}
                                </option>
                            ))}
                        </select>
                    )}

                    <select
                        id="voices-year-select"
                        value={year}
                        onChange={(e) => setYear(e.target.value)}
                        className="rounded-md border-gray-700 bg-gray-900 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                    >
                        <option value="">{t('voices.all_years')}</option>
                        {years.map((y) => (
                            <option key={y} value={y}>
                                {y}
                            </option>
                        ))}
                    </select>

                    {/* Filtro pelo motor de geração de áudio */}
                    <select
                        id="voices-engine-select"
                        value={engineFilter}
                        onChange={(e) => setEngineFilter(e.target.value)}
                        className="rounded-md border-gray-700 bg-gray-900 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                        title={t('voices.filter_engine_title')}
                    >
                        <option value="">{t('voices.filter_engine_all')}</option>
                        {engineOptions.map((engine) => (
                            <option key={engine.id} value={engine.id}>
                                {engine.label}
                            </option>
                        ))}
                    </select>

                    <select
                        id="voices-tag-select"
                        value={tag}
                        onChange={(e) => setTag(e.target.value)}
                        className="rounded-md border-gray-700 bg-gray-900 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                    >
                        <option value="">{t('voices.all_tags')}</option>
                        {availableTags.map((t) => (
                            <option key={t} value={t}>
                                {t}
                            </option>
                        ))}
                    </select>

                    {hasFilters && (
                        <button
                            type="button"
                            onClick={clearFilters}
                            className="flex items-center gap-1.5 rounded-md border border-gray-700 bg-gray-900 px-3 py-2 text-sm text-gray-400 transition hover:text-white"
                            title={t('voices.clear_filters_title')}
                        >
                            <X size={14} />
                            {t('voices.clear')}
                        </button>
                    )}
                </div>

                {/* Ações: Minhas vozes, Vozes locais (filtro), Clonar Voz, Criar voz e nova voz local */}
                <div id="voices-actions" className="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        onClick={toggleOnlyMine}
                        className={`rounded-full px-4 py-2 text-sm font-medium transition ${
                            onlyMine
                                ? 'bg-sky-500 text-white'
                                : 'border border-gray-700 bg-gray-900 text-gray-400 hover:text-white'
                        }`}
                    >
                        {t('voices.my_voices')}
                    </button>

                    {/* Filtro: listar apenas as vozes locais */}
                    <button
                        type="button"
                        onClick={() => setLocalOnly((v) => !v)}
                        className={`rounded-full px-4 py-2 text-sm font-medium transition ${
                            localOnly
                                ? 'bg-emerald-500 text-white'
                                : 'border border-gray-700 bg-gray-900 text-gray-400 hover:text-white'
                        }`}
                    >
                        {t('voices.local_voices')}
                    </button>

                    <button
                        type="button"
                        onClick={() => setCloneOpen(true)}
                        className="rounded-full bg-sky-500 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-400"
                    >
                        {t('voices.clone_voice')}
                    </button>

                    <button
                        type="button"
                        onClick={() => setCreateOpen(true)}
                        className="rounded-full border border-sky-500 bg-transparent px-4 py-2 text-sm font-medium text-sky-400 transition hover:bg-sky-500/10"
                    >
                        {t('voices.create_voice')}
                    </button>

                    <button
                        type="button"
                        onClick={() => setLocalOpen(true)}
                        className="rounded-full border border-emerald-500 bg-transparent px-4 py-2 text-sm font-medium text-emerald-400 transition hover:bg-emerald-500/10"
                        title={t('voices.local_voice_hint')}
                    >
                        {t('voices.new_local_voice')}
                    </button>

                    {/* Backup / restauração das vozes locais (ZIP) — só no
                        filtro de vozes locais */}
                    {localOnly && (
                        <>
                            <button
                                type="button"
                                onClick={handleBackupVoices}
                                className="rounded-full border border-gray-700 bg-gray-900 px-4 py-2 text-sm font-medium text-gray-300 transition hover:text-white"
                                title={t('voices.backup_hint')}
                            >
                                {t('voices.backup_voices')}
                            </button>
                            <button
                                type="button"
                                onClick={() => restoreInputRef.current?.click()}
                                disabled={restoring}
                                className="rounded-full border border-gray-700 bg-gray-900 px-4 py-2 text-sm font-medium text-gray-300 transition hover:text-white disabled:cursor-not-allowed disabled:opacity-50"
                                title={t('voices.restore_hint')}
                            >
                                {restoring ? t('voices.restoring') : t('voices.restore_voices')}
                            </button>
                            <input
                                ref={restoreInputRef}
                                type="file"
                                accept=".zip,application/zip"
                                className="hidden"
                                onChange={handleRestoreSelected}
                            />
                        </>
                    )}
                </div>
            </div>

            <CloneVoiceModal open={cloneOpen} onClose={() => setCloneOpen(false)} />
            <CreateVoiceModal open={createOpen} onClose={() => setCreateOpen(false)} localEngines={localEngines} />
            <LocalVoiceModal open={localOpen} onClose={() => setLocalOpen(false)} localEngines={localEngines} />

            {/* Abas: vozes geradas × vozes de referência */}
            {!fishAudioConfigured && (
                <div className="mb-6 rounded-lg border border-amber-500/30 bg-amber-500/10 px-4 py-2.5 text-sm text-amber-300">
                    {t('voices.fish_unavailable')}
                </div>
            )}
            <div id="voices-tabs" className="mb-6 flex gap-1 border-b border-white/10">
                {([
                    { id: 'generated', label: t('voices.tab_generated') },
                    { id: 'references', label: t('voices.tab_references') },
                ] as const).map((item) => (
                    <button
                        key={item.id}
                        type="button"
                        id={`voices-tab-${item.id}`}
                        onClick={() => setTab(item.id)}
                        className={`-mb-px flex items-center gap-1.5 rounded-t-lg border-b-2 px-4 py-2 text-sm font-medium transition ${
                            tab === item.id
                                ? 'border-sky-400 text-white'
                                : 'border-transparent text-gray-500 hover:text-gray-300'
                        }`}
                    >
                        {item.id === 'generated' ? <Mic size={14} /> : <AudioLines size={14} />}
                        {item.label}
                    </button>
                ))}
            </div>

            {tab === 'references' ? (
                /* ---- Aba: Vozes de referência (biblioteca do usuário) ---- */
                referencesLoading || referenceVoices === null ? (
                    <div className="flex items-center justify-center gap-2 py-16 text-sm text-gray-500">
                        <Loader2 size={16} className="animate-spin" />
                        {t('voices.references_loading')}
                    </div>
                ) : referenceVoices.length === 0 ? (
                    <p className="py-16 text-center text-sm text-gray-500">
                        {t('voices.references_empty')}
                    </p>
                ) : (
                    <div id="voices-references-grid" className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        {referenceVoices.map((voice) => (
                            <div
                                key={voice.id}
                                id={`reference-voice-${voice.id}`}
                                onContextMenu={(e) => {
                                    e.preventDefault();
                                    setRefMenu({ x: e.clientX, y: e.clientY, voice });
                                }}
                                className="flex items-center gap-3 rounded-2xl border border-white/10 bg-gray-900/50 p-4"
                            >
                                {voice.avatar_url ? (
                                    <img
                                        src={voice.avatar_url}
                                        alt={voice.name}
                                        className="h-10 w-10 shrink-0 rounded-full object-cover"
                                    />
                                ) : (
                                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-sky-500/20 text-sm font-semibold text-sky-400">
                                        {voice.name.slice(0, 1).toUpperCase()}
                                    </span>
                                )}
                                <div className="min-w-0 flex-1">
                                    <p className="flex items-center gap-1.5 text-sm font-medium text-white">
                                        <span className="truncate">{voice.name}</span>
                                        {voice.language && (() => {
                                            const flag = flagCountry(voice.language!);
                                            return flag ? (
                                                <img
                                                    src={`https://flagcdn.com/w20/${flag}.png`}
                                                    alt={flag}
                                                    width={16}
                                                    height={12}
                                                    title={voice.language}
                                                    className="shrink-0 rounded-[2px] object-contain"
                                                />
                                            ) : (
                                                <span
                                                    className="shrink-0 rounded bg-white/10 px-1 py-0.5 text-[10px] font-medium uppercase leading-none text-gray-300"
                                                    title={voice.language}
                                                >
                                                    {voice.language}
                                                </span>
                                            );
                                        })()}
                                    </p>
                                    <div className="mt-0.5 flex items-center gap-1">
                                        <button
                                            type="button"
                                            onClick={() => toggleReferencePlay(voice)}
                                            className="flex items-center gap-1 text-xs text-gray-500 transition hover:text-sky-300"
                                        >
                                            {playingRefId === voice.id ? (
                                                <>
                                                    <Pause size={11} /> {t('voices.stop')}
                                                </>
                                            ) : (
                                                <>
                                                    <Play size={11} /> {t('voices.listen')}
                                                </>
                                            )}
                                        </button>
                                        <a
                                            href={voice.audio_url}
                                            download
                                            onClick={(e) => e.stopPropagation()}
                                            className="flex items-center gap-1 text-xs text-gray-500 transition hover:text-sky-300"
                                        >
                                            <Download size={11} /> {t('voices.download')}
                                        </a>
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                )
            ) : (
                <>
            {/* Vozes locais do usuário (locais/ElevenLabs/clonadas) entram na
                lista como cards — mesmos campos e bandeira do catálogo Fish */}
            {error && (
                <p className="mb-6 rounded-md border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-400">
                    {t('voices.api_error', {error})}
                </p>
            )}

            <p className="mb-4 text-sm text-gray-400">
                {localOnly
                    ? t('voices.results', {count: localOnlyCards.length})
                    : t('voices.results', {count: result.total})}
            </p>

            {(localOnly
                ? localOnlyCards.length === 0
                : result.items.length === 0 && (!onlyMine || localCardData.length === 0)) && !error && (
                <p className="py-16 text-center text-sm text-gray-500">
                    {t('voices.no_results')}
                </p>
            )}

            <div className="grid grid-cols-1 gap-2 sm:grid-cols-5">
                {/* Vozes do usuário ("Minhas Vozes" ou filtro de locais):
                    no filtro, apenas as com clipe de referência local */}
                {(localOnly ? localOnlyCards : onlyMine ? localCardData : []).map(({ card, entry }) => (
                    <VoiceCard
                        key={card._id}
                        voice={card}
                        isPlaying={playingId === card._id}
                        onTogglePlay={() => {
                            if (playingId === card._id) {
                                audioRef.current?.pause();
                                setPlayingId(null);
                                return;
                            }
                            void playLocalCard(entry, card._id);
                        }}
                        mine
                        engines={entry.engines ?? []}
                        local={{
                            id: entry.id,
                            language: entry.language ?? null,
                            exampleText: entry.example_text,
                            capabilities: entry.capabilities,
                            referenceAudioPath: entry.reference_audio_path,
                        }}
                        referenceSource={referenceSourceOf(entry)}
                        // Sem amostra local/prévia, o áudio vem da amostra Fish
                        audioAvailable={Boolean(card.samples?.[0]?.audio) || Boolean(entry.fish_audio_voice_id)}
                        onDownloadAudio={() => void downloadLocalCard(entry)}
                    />
                ))}
                {!localOnly && visibleVoices.map((voice) => (
                    <VoiceCard
                        key={voice._id}
                        voice={voice}
                        isPlaying={playingId === voice._id}
                        onTogglePlay={() => togglePlay(voice)}
                        mine={onlyMine || mineFishIds.has(voice._id)}
                        engines={['fish']}
                    />
                ))}
            </div>

            {/* Paginação (do catálogo) — sem sentido no filtro de locais */}
            {!localOnly && (pageNumber > 1 || result.has_more) && (
                <div className="mt-8 flex items-center justify-center gap-3">
                    <button
                        type="button"
                        disabled={pageNumber <= 1}
                        onClick={() => goToPage(pageNumber - 1)}
                        className="flex items-center gap-1 rounded-md border border-gray-700 bg-gray-900 px-3 py-2 text-sm text-gray-300 transition hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        <ChevronLeft size={16} />
                        {t('voices.previous')}
                    </button>
                    <span className="text-sm text-gray-400">{t('voices.page', {page: pageNumber})}</span>
                    <button
                        type="button"
                        disabled={!result.has_more}
                        onClick={() => goToPage(pageNumber + 1)}
                        className="flex items-center gap-1 rounded-md border border-gray-700 bg-gray-900 px-3 py-2 text-sm text-gray-300 transition hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        {t('voices.next')}
                        <ChevronRight size={16} />
                    </button>
                </div>
            )}
                </>
            )}

            {/* Menu de contexto da voz de referência: Editar / Excluir */}
            {refMenu && (
                <div
                    className="fixed z-50 w-44 overflow-hidden rounded-md border border-white/10 bg-gray-900 py-1 shadow-lg"
                    style={{
                        left: Math.min(refMenu.x, window.innerWidth - 190),
                        top: Math.min(refMenu.y, window.innerHeight - 120),
                    }}
                    onClick={(e) => e.stopPropagation()}
                >
                    <button
                        type="button"
                        onClick={() => {
                            setEditingRef(refMenu.voice);
                            setRefForm({ name: refMenu.voice.name, language: refMenu.voice.language ?? '' });
                            setRefError(null);
                            setRefMenu(null);
                        }}
                        className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-300 transition hover:bg-white/10 hover:text-white"
                    >
                        <Pencil size={14} />
                        Editar
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            const voice = refMenu.voice;
                            setRefMenu(null);
                            void deleteRefVoice(voice);
                        }}
                        className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-red-400 transition hover:bg-red-500/10"
                    >
                        <Trash2 size={14} />
                        Excluir
                    </button>
                </div>
            )}

            {/* Modal: editar voz de referência (nome + idioma/bandeira) */}
            {editingRef && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4" onClick={() => setEditingRef(null)}>
                    <div
                        id="reference-edit-modal"
                        className="w-full max-w-md rounded-xl border border-white/10 bg-gray-900 p-6"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h3 className="text-base font-semibold text-white">
                            {t('voices.reference_edit_title')}
                        </h3>

                        <label className="mt-4 block">
                            <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('voices.reference_name_label')}
                            </span>
                            <input
                                id="reference-edit-name"
                                type="text"
                                value={refForm.name}
                                onChange={(e) => setRefForm((form) => ({ ...form, name: e.target.value }))}
                                onKeyDown={(e) => e.key === 'Enter' && void submitRefEdit()}
                                maxLength={120}
                                autoFocus
                                className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                            />
                        </label>

                        <div className="mt-4">
                            <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('local_voice.language_label')}
                            </span>
                            <LanguageSelect
                                id="reference-edit-language"
                                value={refForm.language}
                                onChange={(value) => setRefForm((form) => ({ ...form, language: value }))}
                                emptyLabel={t('local_voice.language_none')}
                            />
                        </div>

                        {refError && (
                            <p className="mt-3 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
                                {refError}
                            </p>
                        )}

                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setEditingRef(null)}
                                disabled={refSaving}
                                className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white disabled:opacity-40"
                            >
                                {t('local_voice.cancel')}
                            </button>
                            <button
                                type="button"
                                onClick={() => void submitRefEdit()}
                                disabled={refSaving || refForm.name.trim() === ''}
                                className="rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:opacity-50"
                            >
                                {refSaving ? t('voices.reference_saving') : t('voices.reference_save')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
