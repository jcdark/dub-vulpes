import VoiceCard from '@/Components/VoiceCard';
import Modal from '@/Components/Modal';
import { appAlert } from '@/Components/Dialog';
import type { FishVoice, LocalVoiceEntry } from '@/Pages/Voices/Index';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { History, Mic, Pause, Play, Search } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

export interface UsedVoice {
    id: number;
    fish_audio_voice_id: string;
    name: string;
    avatar_url: string | null;
}

interface ChooseVoiceModalProps {
    show: boolean;
    onClose: () => void;
    selectedVoiceId: string | null;
    onConfirm: (voiceId: string) => void;
    /** Confirma uma voz canônica local (id da tabela voices) sem adopt. */
    onConfirmLocal?: (voiceId: number) => void;
    processing?: boolean;
    usedVoices?: UsedVoice[];
    localVoices?: LocalVoiceEntry[];
}

interface SearchResult {
    items: FishVoice[];
    total: number;
    has_more: boolean;
}

/** Busca de voz: sem acentos e minúsculas — regra para todo seletor de voz. */
const normalizeText = (value: string) =>
    value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

function availableYears(items: FishVoice[]): number[] {
    const years = new Set<number>();
    for (const voice of items) {
        if (voice.created_at) years.add(new Date(voice.created_at).getFullYear());
    }
    return [...years].sort((a, b) => b - a);
}

export default function ChooseVoiceModal({
    show,
    onClose,
    selectedVoiceId,
    onConfirm,
    onConfirmLocal,
    processing = false,
    usedVoices = [],
    localVoices = [],
}: ChooseVoiceModalProps) {
    const { t } = useTranslation('translation', {keyPrefix: 'choose_voice'});
    const [tab, setTab] = useState<'local' | 'catalog' | 'localOnly'>('catalog');
    const [chosenLocalId, setChosenLocalId] = useState<number | null>(null);
    const [localQuery, setLocalQuery] = useState('');
    const [search, setSearch] = useState('');
    const [language, setLanguage] = useState('');
    const [tag, setTag] = useState('');
    const [year, setYear] = useState('');
    const [gender, setGender] = useState('');
    const [result, setResult] = useState<SearchResult>({ items: [], total: 0, has_more: false });
    const [chosenId, setChosenId] = useState<string | null>(selectedVoiceId);
    const [loading, setLoading] = useState(false);
    const [pageNumber, setPageNumber] = useState(1);
    const [playingId, setPlayingId] = useState<string | null>(null);
    const audioRef = useRef<HTMLAudioElement | null>(null);
    const sampleUrlsRef = useRef<Map<string, string>>(new Map());
    // Amostras Fish resolvidas sob demanda (vozes locais sem clipe próprio)
    const fishSampleCache = useRef(new Map<string, string | null>());

    useEffect(() => {
        if (show) {
            setChosenId(selectedVoiceId);
            setChosenLocalId(null);
            setLocalQuery('');
            setTab('catalog');
            setMineItems([]);
            setMineTotal(0);
            setMineHasMore(false);
            audioRef.current?.pause();
            setPlayingId(null);
        }
    }, [show, selectedVoiceId]);

    const load = useCallback(async (page: number) => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            if (search.trim()) params.set('search', search.trim());
            if (tag) params.set('tag', tag);
            if (language) params.set('language', language);
            params.set('page_number', String(page));

            const response = await fetch(`${route('voices.search')}?${params}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await response.json();
            setResult({ items: json.items ?? [], total: json.total ?? 0, has_more: json.has_more ?? false });
        } catch {
            setResult({ items: [], total: 0, has_more: false });
        } finally {
            setLoading(false);
        }
    }, [search, tag, language]);

    useEffect(() => {
        if (!show) return;
        const timeout = setTimeout(() => load(pageNumber), 400);
        return () => clearTimeout(timeout);
    }, [show, load, pageNumber]);

    useEffect(() => {
        if (show) setPageNumber(1);
    }, [search, tag, language, year, gender, show]);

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

    const toggleUsedVoicePlay = async (voice: UsedVoice) => {
        const key = `used-${voice.id}`;
        if (playingId === key) {
            audioRef.current?.pause();
            setPlayingId(null);
            return;
        }

        let url = sampleUrlsRef.current.get(key);
        if (!url) {
            try {
                const response = await fetch(route('voices.sample', voice.fish_audio_voice_id), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                const json = await response.json();
                url = json.url ?? null;
            } catch {
                url = null;
            }
            if (!url) return;
            sampleUrlsRef.current.set(key, url);
        }

        audioRef.current?.pause();
        const audio = new Audio(url);
        audio.onended = () => setPlayingId(null);
        audioRef.current = audio;
        audio.play().catch(() => setPlayingId(null));
        setPlayingId(key);
    };

    // ---- Cards locais completos (mesmo formato da página Vozes) ----

    const resolveFishSample = async (fishVoiceId: string): Promise<string | null> => {
        if (fishSampleCache.current.has(fishVoiceId)) {
            return fishSampleCache.current.get(fishVoiceId) ?? null;
        }
        try {
            const response = await fetch(route('voices.sample', fishVoiceId), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await response.json();
            const url = json.url ?? null;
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
            await appAlert(t('no_sample'));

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
            await appAlert(t('no_sample'));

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

    const availableTags = [...new Set(result.items.flatMap((voice) => voice.tags ?? []))]
        .filter((t) => t)
        .sort();

    // Filtros de ano e gênero aplicados client-side (como na tela de Vozes)
    const languages = [
        { value: 'pt', label: t('language_portuguese') },
        { value: 'en', label: t('language_english') },
        { value: 'es', label: t('language_spanish') },
        { value: 'ja', label: t('language_japanese') },
        { value: 'zh', label: t('language_chinese') },
    ];
    const genders = [
        { value: 'masculino', label: t('gender_male'), tags: ['male', 'masculino', 'man', 'homem'] },
        { value: 'feminino', label: t('gender_female'), tags: ['female', 'feminino', 'woman', 'mulher'] },
    ];
    const genderTags = genders.find((g) => g.value === gender)?.tags ?? null;
    let visibleItems = result.items;
    if (year) {
        visibleItems = visibleItems.filter(
            (voice) => voice.created_at && new Date(voice.created_at).getFullYear() === Number(year),
        );
    }
    if (genderTags) {
        visibleItems = visibleItems.filter((voice) =>
            genderTags.some((t) => voice.tags?.some((vt) => vt.toLowerCase() === t)),
        );
    }

    /**
     * Vozes da aba "Minhas Vozes" como cards completos — mesmos campos e
     * formato da página Vozes (player, download, menu de contexto). Busca
     * filtra por nome (regra de todo seletor de voz).
     */
    const localCardData = useMemo(() => {
        const needle = normalizeText(localQuery).trim();

        return localVoices
            .filter((voice) => needle === '' || normalizeText(voice.name).includes(needle))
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
                    languages: entry.language ? [entry.language] : undefined,
                    samples: sampleUrl ? [{ title: '', text: '', task_id: '', audio: sampleUrl }] : undefined,
                };

                return { card, entry };
            });
    }, [localVoices, localQuery]);

    // ---- "Minhas vozes" completa (regra do dono, 05/11/2026): canônicas
    // SEM binding Fish (as que não existem no catálogo do Fish Audio) no
    // topo + o catálogo self do usuário com SCROLL INFINITO — a API do
    // Fish pagina de 50 em 50, então carregamos ao rolar
    const localWithoutFish = useMemo(
        () => localCardData.filter(({entry}) => !entry.fish_audio_voice_id),
        [localCardData],
    );
    // Aba "Vozes locais": só as canônicas COM referência de áudio local
    // (reference_audio_path) — mesmo critério do filtro da tela Vozes
    const localOnlyCards = useMemo(
        () => localCardData.filter(({entry}) => entry.reference_audio_path !== null),
        [localCardData],
    );
    // Cards locais exibidos conforme a aba: Minhas vozes (canônicas sem
    // binding Fish + catálogo self) ou Vozes locais (referência local)
    const shownLocalEntries = tab === 'localOnly' ? localOnlyCards : localWithoutFish;
    const [mineItems, setMineItems] = useState<FishVoice[]>([]);
    const [mineTotal, setMineTotal] = useState(0);
    const [mineHasMore, setMineHasMore] = useState(false);
    const [minePage, setMinePage] = useState(1);
    const [mineLoading, setMineLoading] = useState(false);
    const mineSentinelRef = useRef<HTMLDivElement | null>(null);

    const loadMine = useCallback(async (page: number, append: boolean) => {
        setMineLoading(true);
        try {
            const params = new URLSearchParams();
            if (localQuery.trim()) params.set('search', localQuery.trim());
            params.set('page_number', String(page));

            const response = await fetch(`${route('voices.mine')}?${params}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await response.json();
            setMineItems((current) => (append ? [...current, ...(json.items ?? [])] : json.items ?? []));
            setMineTotal(json.total ?? 0);
            setMineHasMore(json.has_more ?? false);
            setMinePage(page);
        } catch {
            if (!append) {
                setMineItems([]);
                setMineTotal(0);
                setMineHasMore(false);
            }
        } finally {
            setMineLoading(false);
        }
    }, [localQuery]);

    // Busca com debounce: página 1 sempre recarrega
    useEffect(() => {
        if (!show || tab !== 'local') return;
        const timeout = setTimeout(() => void loadMine(1, false), 400);
        return () => clearTimeout(timeout);
    }, [show, tab, localQuery, loadMine]);

    // Scroll infinito: sentinel visível + tem mais → próxima página
    useEffect(() => {
        if (tab !== 'local' || !mineHasMore || mineLoading) return;
        const sentinel = mineSentinelRef.current;
        if (!sentinel) return;
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                void loadMine(minePage + 1, true);
            }
        }, { rootMargin: '240px' });
        observer.observe(sentinel);
        return () => observer.disconnect();
    }, [tab, mineHasMore, mineLoading, minePage, loadMine]);

    const years = availableYears(result.items);

    const chosenVoice = result.items.find((v) => v._id === chosenId) ?? null;
    const chosenUsedVoice = usedVoices.find((v) => v.fish_audio_voice_id === chosenId) ?? null;

    return (
        <Modal
            show={show}
            onClose={onClose}
            maxWidth="full"
            dark
            style={{ width: '75vw', maxWidth: '75vw' }}
        >
            <div style={{ height: '75vh', display: 'flex', flexDirection: 'column' }} className="p-6">
                <div className="flex items-center justify-between border-b border-white/10 pb-4">
                    <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                        <Mic size={20} className="text-sky-400" />
                        {t('title')}
                    </h2>
                    <div className="flex items-center gap-2">
                        {onConfirmLocal && (
                            <>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setTab(tab === 'local' ? 'catalog' : 'local');
                                        setChosenLocalId(null);
                                        setChosenId(null);
                                    }}
                                    className={`rounded-full px-3 py-1.5 text-xs font-medium transition ${
                                        tab === 'local'
                                            ? 'bg-emerald-500 text-gray-950'
                                            : 'border border-gray-700 bg-gray-800 text-gray-400 hover:text-white'
                                    }`}
                                >
                                    {t('my_voices')}
                                </button>
                                {/* Vozes locais: canônicas com referência de
                                    áudio local (mesmo critério da tela Vozes) */}
                                <button
                                    type="button"
                                    onClick={() => {
                                        setTab(tab === 'localOnly' ? 'catalog' : 'localOnly');
                                        setChosenLocalId(null);
                                        setChosenId(null);
                                    }}
                                    className={`rounded-full px-3 py-1.5 text-xs font-medium transition ${
                                        tab === 'localOnly'
                                            ? 'bg-sky-500 text-gray-950'
                                            : 'border border-gray-700 bg-gray-800 text-gray-400 hover:text-white'
                                    }`}
                                >
                                    {t('local_only_voices')}
                                </button>
                            </>
                        )}
                        <span className="text-xs text-gray-500">
                            {tab === 'local'
                                ? t('local_voices_count', { count: localWithoutFish.length + mineTotal })
                                : tab === 'localOnly'
                                    ? t('local_only_count', { count: localOnlyCards.length })
                                    : loading
                                        ? t('loading')
                                        : t('voices_count', { count: result.total })}
                        </span>
                    </div>
                </div>

                {tab !== 'catalog' ? (
                    <div className="mt-4 flex min-h-0 flex-1 flex-col">
                        {/* Regra: todo seletor de voz filtra pelo nome digitado */}
                        <div className="relative mb-3 max-w-md">
                            <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"/>
                            <input
                                id="choose-voice-local-search"
                                type="text"
                                value={localQuery}
                                onChange={(e) => setLocalQuery(e.target.value)}
                                placeholder={t('local_search_placeholder')}
                                autoComplete="off"
                                className="w-full rounded-md border border-white/10 bg-gray-900 py-2 pl-9 pr-3 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                            />
                        </div>
                        <div className="min-h-0 flex-1 overflow-y-auto pr-1">
                        {(tab === 'localOnly'
                            ? localOnlyCards.length === 0
                            : localWithoutFish.length === 0 && mineItems.length === 0) ? (
                            <div className="flex flex-col items-center gap-2 py-10 text-center text-sm text-gray-500">
                                <Mic size={32} className="text-gray-700" />
                                {mineLoading ? t('loading') : t('no_local_voices')}
                                {!mineLoading && (
                                    <span className="text-xs">
                                        {t('no_local_voices_hint')}
                                    </span>
                                )}
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-3 xl:grid-cols-4">
                                {/* Minhas vozes: canônicas sem binding Fish
                                    (locais puras e importadas do ElevenLabs);
                                    Vozes locais: só as com referência local */}
                                {shownLocalEntries.map(({ card, entry }) => {
                                    // Usável = a voz gera em ALGUMA engine (fish,
                                    // elevenlabs, chatterbox, qwen3...). O critério
                                    // antigo (capabilities fish/local) apagava as
                                    // vozes importadas do ElevenLabs com binding
                                    // pronto — pareciam "não carregadas"
                                    const usable = (entry.engines ?? []).length > 0;
                                    return (
                                        <div
                                            key={card._id}
                                            className={`rounded-2xl transition ${usable ? '' : 'cursor-not-allowed opacity-50'}`}
                                            title={usable ? undefined : t('no_voice_reference_title')}
                                        >
                                            <VoiceCard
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
                                                selected={chosenLocalId === entry.id}
                                                onSelect={usable ? () => setChosenLocalId(entry.id) : undefined}
                                                mine
                                                engines={entry.engines ?? []}
                                                local={{
                                                    id: entry.id,
                                                    language: entry.language ?? null,
                                                    exampleText: entry.example_text,
                                                    capabilities: entry.capabilities,
                                                    referenceAudioPath: entry.reference_audio_path,
                                                }}
                                                referenceSource={
                                                    entry.fish_audio_voice_id
                                                        ? { kind: 'fish', fishVoiceId: entry.fish_audio_voice_id }
                                                        : entry.preview_url
                                                            ? { kind: 'elevenlabs', voiceId: entry.id }
                                                            : entry.reference_audio_path
                                                                ? { kind: 'local', voiceId: entry.id }
                                                                : undefined
                                                }
                                                // Sem amostra local/prévia, o áudio vem da amostra Fish
                                                audioAvailable={Boolean(card.samples?.[0]?.audio) || Boolean(entry.fish_audio_voice_id)}
                                                onDownloadAudio={() => void downloadLocalCard(entry)}
                                            />
                                        </div>
                                    );
                                })}

                                {/* Catálogo self do usuário (Fish Audio): scroll
                                    infinito — escolher aqui adota a voz e cria o
                                    registro canônico no confirm. Só na aba
                                    "Minhas vozes" (vozes locais não tem catálogo) */}
                                {tab === 'local' && mineItems.map((voice) => (
                                    <VoiceCard
                                        key={voice._id}
                                        voice={voice}
                                        isPlaying={playingId === voice._id}
                                        onTogglePlay={() => togglePlay(voice)}
                                        selected={chosenId === voice._id}
                                        onSelect={() => setChosenId(voice._id)}
                                        mine
                                        engines={['fish']}
                                    />
                                ))}

                                {tab === 'local' && mineLoading && (
                                    <p className="col-span-full py-4 text-center text-sm text-gray-500">
                                        {t('loading')}
                                    </p>
                                )}
                                {/* Sentinel do scroll infinito */}
                                {tab === 'local' && <div ref={mineSentinelRef} className="col-span-full h-1" />}
                            </div>
                        )}
                        </div>
                    </div>
                ) : (
                <>
                {/* Busca e filtros */}
                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <div className="flex min-w-[240px] flex-1 max-w-xl items-center gap-2 rounded-lg border border-white/10 bg-gray-800 px-3">
                        <Search size={16} className="shrink-0 text-gray-500" />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={t('search_placeholder')}
                            className="w-full bg-transparent py-2.5 text-sm text-white placeholder-gray-500 focus:outline-none"
                        />
                    </div>

                    <select
                        value={tag}
                        onChange={(e) => setTag(e.target.value)}
                        className="rounded-md border-gray-700 bg-gray-800 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                    >
                        <option value="">{t('all_tags')}</option>
                        {availableTags.map((t) => (
                            <option key={t} value={t}>
                                {t}
                            </option>
                        ))}
                    </select>

                    <select
                        value={language}
                        onChange={(e) => setLanguage(e.target.value)}
                        className="rounded-md border-gray-700 bg-gray-800 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                    >
                        <option value="">{t('all_languages')}</option>
                        {languages.map((lang) => (
                            <option key={lang.value} value={lang.value}>
                                {lang.label}
                            </option>
                        ))}
                    </select>

                    <select
                        id="choose-voice-year-select"
                        value={year}
                        onChange={(e) => setYear(e.target.value)}
                        className="rounded-md border-gray-700 bg-gray-800 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                    >
                        <option value="">{t('all_years')}</option>
                        {years.map((y) => (
                            <option key={y} value={y}>
                                {y}
                            </option>
                        ))}
                    </select>

                    <select
                        id="choose-voice-gender-select"
                        value={gender}
                        onChange={(e) => setGender(e.target.value)}
                        className="rounded-md border-gray-700 bg-gray-800 py-2 px-3 text-sm text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                    >
                        <option value="">{t('all_genders')}</option>
                        {genders.map((g) => (
                            <option key={g.value} value={g.value}>
                                {g.label}
                            </option>
                        ))}
                    </select>
                </div>

                {/* Conteúdo dividido: 75% busca fish-audio / 25% locutores usados */}
                <div className="mt-4 flex min-h-0 flex-1 gap-4">
                    {/* Coluna 75%: lista de vozes da busca */}
                    <div className="colun-list-voices-modal flex min-h-0 min-w-0 flex-1 flex-col overflow-y-auto pr-1">
                        {loading && result.items.length === 0 && (
                            <p className="py-10 text-center text-sm text-gray-500">{t('loading_voices')}</p>
                        )}

                        {!loading && result.items.length === 0 && (
                            <div className="flex flex-col items-center gap-2 py-10 text-center text-sm text-gray-500">
                                <Mic size={32} className="text-gray-700" />
                                {t('no_voices_found')}
                            </div>
                        )}

                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3 xl:grid-cols-4">
                            {visibleItems.map((voice) => {
                                const selected = chosenId === voice._id;
                                return (
                                    <div
                                        key={voice._id}
                                        onClick={() => setChosenId(voice._id)}
                                        className={`cursor-pointer rounded-2xl transition ${
                                            selected ? 'ring-2 ring-sky-400' : ''
                                        }`}
                                    >
                                        <VoiceCard
                                            voice={voice}
                                            isPlaying={playingId === voice._id}
                                            onTogglePlay={() => togglePlay(voice)}
                                        />
                                    </div>
                                );
                            })}
                        </div>

                        {(pageNumber > 1 || result.has_more) && result.items.length > 0 && (
                            <div className="flex items-center justify-center gap-3 pt-4">
                                <button
                                    type="button"
                                    disabled={pageNumber <= 1 || loading}
                                    onClick={() => setPageNumber((p) => Math.max(1, p - 1))}
                                    className="flex items-center gap-1 rounded-md border border-gray-700 bg-gray-800 px-3 py-1.5 text-xs text-gray-300 transition hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    <ChevronLeft size={14} />
                                    {t('previous')}
                                </button>
                                <span className="text-xs text-gray-500">{t('page', { page: pageNumber })}</span>
                                <button
                                    type="button"
                                    disabled={!result.has_more || loading}
                                    onClick={() => setPageNumber((p) => p + 1)}
                                    className="flex items-center gap-1 rounded-md border border-gray-700 bg-gray-800 px-3 py-1.5 text-xs text-gray-300 transition hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    {t('next')}
                                    <ChevronRight size={14} />
                                </button>
                            </div>
                        )}
                    </div>

                    {/* Coluna 25%: locutores já usados no projeto */}
                    <div
                        id="used-voices-column"
                        className="flex w-1/4 min-w-0 shrink-0 flex-col overflow-hidden rounded-xl border border-white/10 bg-gray-900/50"
                    >
                        <div className="flex items-center gap-2 border-b border-white/10 px-3 py-2.5">
                            <History size={14} className="text-sky-400" />
                            <span className="text-xs font-semibold uppercase tracking-wide text-gray-400">
                                {t('used_in_project')}
                            </span>
                        </div>
                        <div id="used-voices-list" className="min-h-0 flex-1 overflow-y-auto p-2">
                            {usedVoices.length === 0 ? (
                                <p className="py-8 text-center text-xs text-gray-600">
                                    {t('no_used_voices')}
                                </p>
                            ) : (
                                <div className="space-y-1">
                                    {usedVoices.map((voice) => {
                                        const selected = chosenId === voice.fish_audio_voice_id;
                                        const usedKey = `used-${voice.id}`;
                                        const isUsedPlaying = playingId === usedKey;
                                        return (
                                            <div
                                                key={voice.id}
                                                className="group/used"
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => setChosenId(voice.fish_audio_voice_id)}
                                                    className={`flex w-full items-center gap-2.5 rounded-lg border px-2.5 py-2 text-left transition ${
                                                        selected
                                                            ? 'border-sky-400 bg-sky-500/10 ring-1 ring-sky-400'
                                                            : 'border-transparent hover:border-white/10 hover:bg-white/5'
                                                    }`}
                                                    title={voice.name}
                                                >
                                                    <span className="relative h-8 w-8 shrink-0">
                                                        {voice.avatar_url ? (
                                                            <img
                                                                src={voice.avatar_url}
                                                                alt={voice.name}
                                                                className="h-full w-full rounded-full object-cover"
                                                            />
                                                        ) : (
                                                            <span className="flex h-full w-full items-center justify-center rounded-full bg-sky-500/20 text-xs font-semibold text-sky-400">
                                                                {voice.name.slice(0, 1).toUpperCase()}
                                                            </span>
                                                        )}
                                                        <span
                                                            role="button"
                                                            tabIndex={0}
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                void toggleUsedVoicePlay(voice);
                                                            }}
                                                            onKeyDown={(e) => {
                                                                if (e.key === 'Enter' || e.key === ' ') {
                                                                    e.stopPropagation();
                                                                    void toggleUsedVoicePlay(voice);
                                                                }
                                                            }}
                                                            className="absolute inset-0 flex cursor-pointer items-center justify-center rounded-full bg-black/40 text-white transition-opacity focus:outline-none"
                                                            title={isUsedPlaying ? t('pause_sample') : t('play_sample')}
                                                        >
                                                            {isUsedPlaying ? (
                                                                <Pause size={12} />
                                                            ) : (
                                                                <Play size={12} className="ml-0.5 opacity-0 transition-opacity group-hover/used:opacity-100" />
                                                            )}
                                                        </span>
                                                    </span>
                                                    <span className="min-w-0 flex-1 truncate text-xs font-medium text-gray-200">
                                                        {voice.name}
                                                    </span>
                                                </button>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    </div>
                </div>

                </>
                )}

                {/* Ações */}
                <div className="mt-6 flex items-center justify-between border-t border-white/10 pt-4">
                    {tab !== 'catalog' ? (
                        <span className="text-xs text-gray-500">
                            {chosenLocalId !== null
                                ? t('selected_speaker', {
                                      name: localVoices.find((v) => v.id === chosenLocalId)?.name ?? '',
                                  })
                                : chosenId !== null
                                    ? (<>
                                        {t('selected_speaker_label')}{' '}
                                        <span className="text-gray-300">
                                            {mineItems.find((v) => v._id === chosenId)?.name}
                                        </span>
                                    </>)
                                    : t('select_local_voice')}
                        </span>
                    ) : chosenVoice || chosenUsedVoice ? (
                        <span className="text-xs text-gray-500">
                            {t('selected_speaker_label')}{' '}
                            <span className="text-gray-300">
                                {(chosenVoice ?? chosenUsedVoice)?.name}
                            </span>
                        </span>
                    ) : (
                        <span className="text-xs text-gray-600">{t('select_voice')}</span>
                    )}

                    <div className="flex gap-3">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                        >
                            {t('cancel')}
                        </button>
                        <button
                            type="button"
                            disabled={
                                processing
                                || (tab !== 'catalog'
                                    ? chosenLocalId === null && chosenId === null
                                    : chosenId === null)
                            }
                            onClick={() => {
                                if (tab !== 'catalog') {
                                    // Voz canônica (local ou de "Minhas vozes")
                                    // direto; voz do catálogo self passa pelo
                                    // onConfirm, que adota/cria
                                    if (chosenLocalId !== null && onConfirmLocal) onConfirmLocal(chosenLocalId);
                                    else if (chosenId !== null) onConfirm(chosenId);
                                } else if (chosenId !== null) {
                                    onConfirm(chosenId);
                                }
                            }}
                            className="rounded-md bg-sky-500 px-6 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {processing ? t('linking') : t('confirm')}
                        </button>
                    </div>
                </div>
            </div>
        </Modal>
    );
}
