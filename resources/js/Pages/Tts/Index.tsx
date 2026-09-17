import AppLayout from '@/Layouts/AppLayout';
import AvatarSelect from '@/Components/AvatarSelect';
import EmotionTextarea from '@/Components/Editor/EmotionTextarea';
import GenerationStepsModal from '@/Components/Editor/GenerationStepsModal';
import type {EmotionData} from '@/Components/Editor/editorTypes';
import {buildModalSteps} from '@/Components/Editor/generationSteps';
import {startJobPolling} from '@/Components/Editor/useJobPolling';
import BooksPanel from '@/Components/Tts/BooksPanel';
import SaveToBookModals, {type SaveContextMenu} from '@/Components/Tts/SaveToBookModals';
import {
    base64ToFile,
    decodeBase64,
    formatDateTime,
} from '@/Components/Tts/ttsTypes';
import type {
    BookAudioEntry,
    GeneratedAudio,
    GenProgress,
    HybridStatus,
    ReferenceVoiceOption,
    TtsBookEntry,
    TtsEngineOption,
} from '@/Components/Tts/ttsTypes';
import { Head, usePage } from '@inertiajs/react';
import { appAlert, appConfirm } from '@/Components/Dialog';
import axios from 'axios';
import {
    BookOpen, Download, Loader2, Mic, Pause, Play, Plus, Speech, Trash2,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface Props {
    emotions?: EmotionData[];
}

/**
 * Tela "TTS (Text to Speak)": geração de áudio com qualquer motor de voz
 * do sistema — Fish Audio e ElevenLabs (nuvem) ou Chatterbox Multilingual
 * V3, Qwen3-TTS e Fish Speech V1/V2 (locais). No menu esquerdo, "Livros"
 * guarda os áudios gerados em grupos do usuário; o que não é salvo fica
 * apenas na sessão do navegador (nada é armazenado no sistema).
 */
export default function TtsIndex() {
    const { t } = useTranslation();
    // Emoções para o autocomplete "[..." no campo de texto
    const emotions = (usePage().props as Props).emotions ?? [];

    // ---- Menu lateral: Geração TTS × Livros ----
    const [view, setView] = useState<'generate' | 'books'>('generate');
    const [books, setBooks] = useState<TtsBookEntry[] | null>(null);
    const [selectedBookId, setSelectedBookId] = useState<number | null>(null);
    const [bookAudios, setBookAudios] = useState<BookAudioEntry[] | null>(null);
    const [audiosLoading, setAudiosLoading] = useState(false);
    const [newBookName, setNewBookName] = useState('');
    const [creatingBook, setCreatingBook] = useState(false);

    // ---- Geração ----
    const [engines, setEngines] = useState<TtsEngineOption[]>([]);
    const [hybrid, setHybrid] = useState<HybridStatus>({enabled: false, sts_label: null});
    const [engineId, setEngineId] = useState('');
    const [voiceId, setVoiceId] = useState<number | ''>('');
    const [referenceVoices, setReferenceVoices] = useState<ReferenceVoiceOption[]>([]);
    const [referenceVoiceId, setReferenceVoiceId] = useState<number | ''>('');
    const [text, setText] = useState('');
    const [generating, setGenerating] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [generated, setGenerated] = useState<GeneratedAudio[]>([]);
    const [playingId, setPlayingId] = useState<string | null>(null);
    const audioRef = useRef<HTMLAudioElement | null>(null);

    // ---- Progresso da geração (job assíncrono + modal bloqueante) ----
    const [genProgress, setGenProgress] = useState<GenProgress | null>(null);
    const generationPollerRef = useRef<{begin: (jobId: number) => void; stop: () => void} | null>(null);

    // ---- Salvar em livro (botão direito) ----
    const [contextMenu, setContextMenu] = useState<SaveContextMenu | null>(null);
    const [saveTarget, setSaveTarget] = useState<{ audio: GeneratedAudio; book: TtsBookEntry } | null>(null);
    const [saveTitle, setSaveTitle] = useState('');
    const [saving, setSaving] = useState(false);
    const [saveError, setSaveError] = useState<string | null>(null);
    const [newBookForSave, setNewBookForSave] = useState<GeneratedAudio | null>(null);
    const [newBookSaveName, setNewBookSaveName] = useState('');
    const [newBookSaveError, setNewBookSaveError] = useState<string | null>(null);

    // Player dos áudios salvos nos livros
    const [playingAudioId, setPlayingAudioId] = useState<number | null>(null);
    const savedAudioRef = useRef<HTMLAudioElement | null>(null);

    // Export do livro (download único)
    const [exportingBook, setExportingBook] = useState(false);

    const stopAudio = () => {
        audioRef.current?.pause();
        audioRef.current = null;
        setPlayingId(null);
    };

    const stopSavedAudio = () => {
        savedAudioRef.current?.pause();
        savedAudioRef.current = null;
        setPlayingAudioId(null);
    };

    const refreshBooks = () => {
        axios
            .get(route('tts.books'))
            .then(({ data }) => setBooks((data.books ?? []) as TtsBookEntry[]))
            .catch(() => setBooks([]));
    };

    useEffect(() => {
        setText(t('tts.sample_text_default'));
        refreshBooks();
        axios
            .get(route('tts.engines'))
            .then(({ data }) => {
                const list = (data.engines ?? []) as TtsEngineOption[];
                setEngines(list);
                setHybrid((data.hybrid ?? {enabled: false, sts_label: null}) as HybridStatus);
                const usable = list.find(
                    (engine) => engine.voices.length > 0 && (engine.kind !== 'cloud' || engine.configured),
                );
                setEngineId(usable?.id ?? list[0]?.id ?? '');
                setVoiceId(usable?.voices[0]?.id ?? '');
            })
            .catch(() => setEngines([]));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Vozes de referência (troca de timbre) só no modo híbrido
    useEffect(() => {
        if (!hybrid.enabled) {
            setReferenceVoiceId('');
            return;
        }
        axios
            .get(route('referenceVoices.all'))
            .then(({ data }) => setReferenceVoices((data.voices ?? []) as ReferenceVoiceOption[]))
            .catch(() => setReferenceVoices([]));
    }, [hybrid.enabled]);

    // Áudios do livro selecionado
    useEffect(() => {
        if (view !== 'books' || selectedBookId === null) return;
        setAudiosLoading(true);
        axios
            .get(route('tts.books.audios', selectedBookId))
            .then(({ data }) => setBookAudios((data.audios ?? []) as BookAudioEntry[]))
            .catch(() => setBookAudios([]))
            .finally(() => setAudiosLoading(false));
    }, [view, selectedBookId]);

    // Fecha o menu de contexto em qualquer clique/scroll fora dele
    useEffect(() => {
        if (!contextMenu) return;
        const close = () => setContextMenu(null);
        window.addEventListener('click', close);
        window.addEventListener('scroll', close, true);
        return () => {
            window.removeEventListener('click', close);
            window.removeEventListener('scroll', close, true);
        };
    }, [contextMenu]);

    useEffect(() => () => {
        stopAudio();
        stopSavedAudio();
        generationPollerRef.current?.stop();
    }, []);

    const selectedEngine = engines.find((engine) => engine.id === engineId) ?? null;

    const changeEngine = (id: string) => {
        setEngineId(id);
        const engine = engines.find((item) => item.id === id);
        setVoiceId(engine?.voices[0]?.id ?? '');
    };

    const togglePlay = (audio: GeneratedAudio) => {
        if (playingId === audio.id) {
            stopAudio();
            return;
        }
        stopAudio();
        const url = URL.createObjectURL(new Blob([decodeBase64(audio.base64)], {type: audio.mime}));
        const player = new Audio(url);
        player.onended = () => {
            URL.revokeObjectURL(url);
            setPlayingId(null);
        };
        audioRef.current = player;
        setPlayingId(audio.id);
        player.play().catch(() => URL.revokeObjectURL(url));
    };

    const toggleSavedPlay = (audio: BookAudioEntry) => {
        if (playingAudioId === audio.id) {
            stopSavedAudio();
            return;
        }
        stopSavedAudio();
        const player = new Audio(audio.audio_url);
        player.onended = () => setPlayingAudioId(null);
        savedAudioRef.current = player;
        setPlayingAudioId(audio.id);
        player.play().catch(() => setPlayingAudioId(null));
    };

    const download = (audio: GeneratedAudio) => {
        const url = URL.createObjectURL(new Blob([decodeBase64(audio.base64)], {type: audio.mime}));
        const link = document.createElement('a');
        link.href = url;
        link.download = audio.filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    };

    const downloadSaved = (audio: BookAudioEntry) => {
        const link = document.createElement('a');
        link.href = audio.audio_url;
        link.download = `${audio.title.replace(/[\\/:*?"<>|]/g, '')}.mp3`;
        document.body.appendChild(link);
        link.click();
        link.remove();
    };

    /** Atualiza status/labels dos motores sem mudar a seleção atual. */
    const refreshEngineStatuses = () => {
        axios
            .get(route('tts.engines'))
            .then(({ data }) => {
                setEngines((data.engines ?? []) as TtsEngineOption[]);
                setHybrid((data.hybrid ?? {enabled: false, sts_label: null}) as HybridStatus);
            })
            .catch(() => undefined);
    };

    /** Encerra o polling da geração (intervalo + spinner do botão). */
    const stopGenerationPoll = () => {
        generationPollerRef.current?.stop();
        setGenerating(false);
    };

    /**
     * Acompanha o job assíncrono (UX única para todos os motores): alimenta
     * o modal bloqueante com o plano de etapas (ejeção/carga/TTS/STS) e
     * recebe o áudio em base64 quando pronto. Tolerante a falhas transitórias
     * — só desiste após 3 erros seguidos ou 15 min de execução.
     */
    const pollGeneration = (
        generationId: number,
        engineLabel: string,
        voiceName: string,
        createdAt: string,
    ) => {
        const poller = startJobPolling<{
            status?: string;
            stage?: string | null;
            error?: string | null;
            steps?: GenProgress['steps'];
            audio_base64?: string;
            filename?: string;
            mime?: string;
            reference_name?: string;
        }>({
            statusUrlFor: (id) => route('tts.generations.status', id),
            intervalMs: 1500,
            maxFailures: 3,
            maxDurationMs: 15 * 60 * 1000,
            authLostOn401: true,
            onAuthLost: () => {
                setGenProgress(null);
                window.location.reload();
            },
            onStatus: (data, api) => {
                const steps = data.steps ?? [];
                const status = String(data.status ?? 'queued');
                setGenProgress({
                    steps,
                    stage: data.stage ?? null,
                    status,
                    error: data.error ?? null,
                });

                if (status === 'ready') {
                    stopGenerationPoll();

                    if (data.audio_base64) {
                        setGenerated((prev) => [
                            {
                                id: `tts-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
                                filename: String(data.filename ?? 'tts.mp3'),
                                mime: String(data.mime ?? 'audio/mpeg'),
                                base64: String(data.audio_base64 ?? ''),
                                engineLabel,
                                voiceName,
                                referenceName: data.reference_name ? String(data.reference_name) : null,
                                createdAt,
                                saves: [],
                            },
                            ...prev,
                        ]);
                        setGenProgress(null);
                    } else {
                        // entrega única já consumida (polling atrasado)
                        setGenProgress(null);
                        void appAlert(t('tts.delivery_lost'), {danger: true});
                    }

                    // residência mudou (motor carregado/ejetado): atualiza labels
                    refreshEngineStatuses();
                } else if (status === 'failed') {
                    // modal permanece aberto mostrando o erro (fecha no botão)
                    stopGenerationPoll();
                }
            },
            onGiveUp: () => {
                stopGenerationPoll();
                setGenProgress((current) => current
                    ? {...current, error: current.error ?? t('tts.status_poll_failed')}
                    : current);
            },
        });
        generationPollerRef.current = poller;
        poller.begin(generationId);
    };

    const generate = async () => {
        if (!engineId || voiceId === '' || !text.trim()) return;

        setError(null);
        setGenerating(true);
        stopAudio();
        setGenProgress({steps: [], stage: null, status: 'queued', error: null});

        const engineLabel = selectedEngine?.label ?? engineId;
        const voiceName = selectedEngine?.voices.find((voice) => voice.id === voiceId)?.name ?? '';
        const createdAt = new Date().toISOString();

        try {
            const { data } = await axios.post(route('tts.generate'), {
                engine: engineId,
                voice_id: voiceId,
                text: text.trim(),
                reference_voice_id: referenceVoiceId === '' ? undefined : referenceVoiceId,
            });
            pollGeneration(Number(data.generation), engineLabel, voiceName, createdAt);
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            setError(data?.message ?? t('tts.generate_error'));
            setGenProgress(null);
            setGenerating(false);
        }
    };

    const createBook = async (name: string): Promise<TtsBookEntry | null> => {
        const trimmed = name.trim();
        if (trimmed === '') return null;
        const { data } = await axios.post(route('tts.books.store'), {name: trimmed});
        refreshBooks();
        return (data.book ?? null) as TtsBookEntry | null;
    };

    const submitNewBook = async () => {
        if (creatingBook || newBookName.trim() === '') return;
        setCreatingBook(true);
        try {
            await createBook(newBookName);
            setNewBookName('');
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            await appAlert(data?.message ?? t('tts.books_create_error'), {danger: true});
        } finally {
            setCreatingBook(false);
        }
    };

    const deleteBook = async (book: TtsBookEntry) => {
        const confirmed = await appConfirm(t('tts.books_delete_confirm', {name: book.name}), {danger: true, confirmLabel: t('tts.books_delete')});
        if (!confirmed) return;
        try {
            await axios.delete(route('tts.books.destroy', book.id));
            if (selectedBookId === book.id) {
                setSelectedBookId(null);
                setBookAudios(null);
            }
            refreshBooks();
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            await appAlert(data?.message ?? t('tts.books_create_error'), {danger: true});
        }
    };

    const deleteSavedAudio = async (audio: BookAudioEntry) => {
        if (playingAudioId === audio.id) stopSavedAudio();
        try {
            await axios.delete(route('tts.audios.destroy', audio.id));
            setBookAudios((prev) => (prev ?? []).filter((item) => item.id !== audio.id));
            refreshBooks();
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            await appAlert(data?.message ?? t('tts.books_create_error'), {danger: true});
        }
    };

    /** Drag-drop: soltou sobre o alvo → move e persiste a nova ordem. */
    const reorderBookAudios = async (draggedId: number, targetId: number) => {
        if (draggedId === targetId) return;

        const current = bookAudios ?? [];
        const from = current.findIndex((item) => item.id === draggedId);
        const to = current.findIndex((item) => item.id === targetId);
        if (from < 0 || to < 0) return;

        const next = [...current];
        const [moved] = next.splice(from, 1);
        next.splice(to, 0, moved);
        setBookAudios(next);

        try {
            await axios.post(route('tts.books.audios.reorder', selectedBookId), {
                ids: next.map((item) => item.id),
            });
        } catch {
            // falha ao persistir: recarrega a ordem do servidor
            axios
                .get(route('tts.books.audios', selectedBookId))
                .then(({ data }) => setBookAudios((data.audios ?? []) as BookAudioEntry[]))
                .catch(() => undefined);
        }
    };

    /** Importar Audio Livro: baixa o arquivo único com todos os áudios. */
    const exportBook = async (book: TtsBookEntry) => {
        if (exportingBook) return;
        setExportingBook(true);
        try {
            const response = await axios.get(route('tts.books.export', book.id), {
                responseType: 'blob',
            });

            const disposition = String(response.headers?.['content-disposition'] ?? '');
            const match = disposition.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i);
            const filename = match?.[1]
                ? decodeURIComponent(match[1])
                : `${book.name.replace(/[\\/:*?"<>|]/g, '')}.audio`;

            const url = URL.createObjectURL(response.data);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        } catch (requestError) {
            const blob = (requestError as {response?: {data?: Blob}})?.response?.data;
            // erros vêm como blob (responseType blob) — lê a mensagem JSON
            let message: string | undefined;
            if (blob instanceof Blob) {
                try {
                    message = JSON.parse(await blob.text())?.message;
                } catch {
                    message = undefined;
                }
            }
            await appAlert(message ?? t('tts.export_error'), {danger: true});
        } finally {
            setExportingBook(false);
        }
    };

    const submitNewBookForSave = async () => {
        if (saving || newBookSaveName.trim() === '' || !newBookForSave) return;
        setSaving(true);
        setNewBookSaveError(null);
        try {
            const book = await createBook(newBookSaveName);
            if (book) {
                const audio = newBookForSave;
                setNewBookForSave(null);
                setNewBookSaveName('');
                setSaveTarget({audio, book});
                setSaveTitle(audio.filename.replace(/\.[^.]+$/, ''));
            }
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            setNewBookSaveError(data?.message ?? t('tts.books_create_error'));
        } finally {
            setSaving(false);
        }
    };

    const submitSaveToBook = async () => {
        if (saving || !saveTarget || saveTitle.trim() === '') return;
        setSaving(true);
        setSaveError(null);
        try {
            const formData = new FormData();
            formData.append('title', saveTitle.trim());
            formData.append('audio', base64ToFile(saveTarget.audio));
            formData.append('engine', saveTarget.audio.engineLabel);
            if (saveTarget.audio.voiceName) formData.append('voice_name', saveTarget.audio.voiceName);
            if (saveTarget.audio.referenceName) formData.append('reference_name', saveTarget.audio.referenceName);

            const { data } = await axios.post(
                route('tts.books.audios.store', saveTarget.book.id),
                formData,
                {headers: {'Content-Type': 'multipart/form-data'}},
            );

            await appAlert(data?.message ?? t('tts.saved_ok'), {success: true});
            // Marca no item gerado: título escolhido + livro de destino
            const savedAudioId = saveTarget.audio.id;
            const savedBook = saveTarget.book;
            const savedTitle = saveTitle.trim();
            setSaveTarget(null);
            setSaveTitle('');
            setGenerated((prev) => prev.map((item) => item.id === savedAudioId
                ? {
                    ...item,
                    saves: [
                        ...item.saves.filter((save) => save.bookId !== savedBook.id),
                        { bookId: savedBook.id, bookName: savedBook.name, title: savedTitle },
                    ],
                }
                : item,
            ));
            refreshBooks();
            if (selectedBookId === savedBook.id) {
                setBookAudios((prev) => [(data.audio ?? null) as BookAudioEntry, ...(prev ?? [])].filter(Boolean));
            }
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            const firstError = response?.errors ? Object.values(response.errors)[0]?.[0] : undefined;
            setSaveError(firstError ?? response?.message ?? t('tts.save_error'));
        } finally {
            setSaving(false);
        }
    };

    const openContextMenu = (event: React.MouseEvent, audio: GeneratedAudio) => {
        event.preventDefault();
        setContextMenu({x: event.clientX, y: event.clientY, audio});
    };

    const engineOptionLabel = (engine: TtsEngineOption) => {
        const suffix = engine.kind === 'cloud'
            ? (engine.configured ? t('tts.engine_cloud') : t('tts.engine_no_key'))
            : (engine.status === 'ready' ? t('tts.engine_loaded') : t('tts.engine_local'));
        return `${engine.label} ${suffix}`;
    };

    const selectedBook = (books ?? []).find((book) => book.id === selectedBookId) ?? null;

    return (
        <AppLayout title={t('tts.title')}>
            <Head title={t('tts.title')}/>

            <div className="mb-6">
                <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                    <Speech size={20} className="text-sky-400"/>
                    {t('tts.title')}
                </h2>
                <p className="mt-1 text-sm text-gray-500">{t('tts.subtitle')}</p>
            </div>

            <div className="flex items-start gap-6">
                {/* Menu lateral: Geração TTS × Livros */}
                <aside id="tts-side-menu" className="w-56 shrink-0 rounded-2xl border border-white/10 bg-gray-900/50 p-2">
                    <button
                        type="button"
                        id="tts-menu-generate"
                        onClick={() => {
                            setView('generate');
                            stopSavedAudio();
                        }}
                        className={`flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium transition ${
                            view === 'generate'
                                ? 'bg-sky-500/15 text-sky-300'
                                : 'text-gray-400 hover:bg-white/5 hover:text-white'
                        }`}
                    >
                        <Speech size={16}/>
                        {t('tts.menu_generate')}
                    </button>

                    <button
                        type="button"
                        id="tts-menu-books"
                        onClick={() => {
                            setView('books');
                            stopAudio();
                        }}
                        className={`mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium transition ${
                            view === 'books'
                                ? 'bg-sky-500/15 text-sky-300'
                                : 'text-gray-400 hover:bg-white/5 hover:text-white'
                        }`}
                    >
                        <BookOpen size={16}/>
                        {t('tts.menu_books')}
                    </button>

                    {view === 'books' && (
                        <div className="mt-2 space-y-1 border-l border-white/10 pl-2">
                            {(books ?? []).map((book) => (
                                <button
                                    key={book.id}
                                    type="button"
                                    onClick={() => setSelectedBookId(book.id)}
                                    className={`flex w-full items-center justify-between gap-2 rounded-md px-2.5 py-1.5 text-left text-xs transition ${
                                        selectedBookId === book.id
                                            ? 'bg-white/10 text-white'
                                            : 'text-gray-400 hover:bg-white/5 hover:text-gray-200'
                                    }`}
                                >
                                    <span className="truncate">{book.name}</span>
                                    <span className="shrink-0 text-[10px] text-gray-500">{book.audios_count}</span>
                                </button>
                            ))}

                            <div className="flex gap-1 pt-1">
                                <input
                                    id="tts-new-book-name"
                                    type="text"
                                    value={newBookName}
                                    onChange={(e) => setNewBookName(e.target.value)}
                                    onKeyDown={(e) => e.key === 'Enter' && void submitNewBook()}
                                    placeholder={t('tts.books_new_placeholder')}
                                    maxLength={120}
                                    className="min-w-0 flex-1 rounded-md border border-white/10 bg-gray-900 px-2 py-1.5 text-xs text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                                />
                                <button
                                    type="button"
                                    onClick={() => void submitNewBook()}
                                    disabled={creatingBook || newBookName.trim() === ''}
                                    className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-sky-500 text-gray-950 transition hover:bg-sky-400 disabled:opacity-40"
                                    title={t('tts.books_create')}
                                >
                                    {creatingBook ? <Loader2 size={12} className="animate-spin"/> : <Plus size={14}/>}
                                </button>
                            </div>
                        </div>
                    )}
                </aside>

                <div className="min-w-0 flex-1">
                    {view === 'books' ? (
                        /* ---- Painel: Livros (áudios salvos) ---- */
                        <BooksPanel
                            selectedBook={selectedBook}
                            bookAudios={bookAudios}
                            loading={audiosLoading}
                            exporting={exportingBook}
                            playingAudioId={playingAudioId}
                            onExport={(book) => void exportBook(book)}
                            onDeleteBook={(book) => void deleteBook(book)}
                            onTogglePlay={toggleSavedPlay}
                            onDownload={downloadSaved}
                            onDeleteAudio={(audio) => void deleteSavedAudio(audio)}
                            onReorder={(draggedId, targetId) => void reorderBookAudios(draggedId, targetId)}
                        />
                    ) : (
                        /* ---- Painel: Geração TTS ---- */
                        <>
                            <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                                <div className="flex flex-col gap-4">
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <label className="flex flex-col gap-1">
                                            <span className="text-xs font-medium text-gray-300">{t('tts.engine_label')}</span>
                                            <select
                                                id="tts-engine-select"
                                                value={engineId}
                                                onChange={(e) => changeEngine(e.target.value)}
                                                className="rounded-md border border-gray-700 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                                            >
                                                {engines.map((engine) => (
                                                    <option key={engine.id} value={engine.id}>
                                                        {engineOptionLabel(engine)}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>

                                        <div className="flex flex-col gap-1">
                                            <span className="text-xs font-medium text-gray-300">{t('tts.voice_label')}</span>
                                            <AvatarSelect
                                                id="tts-voice-select"
                                                value={voiceId}
                                                options={(selectedEngine?.voices ?? []).map((voice) => ({
                                                    value: voice.id,
                                                    label: voice.name,
                                                    avatarUrl: voice.avatar_url,
                                                }))}
                                                onChange={(value) => setVoiceId(value === '' ? '' : Number(value))}
                                                disabled={!selectedEngine || selectedEngine.voices.length === 0}
                                            />
                                        </div>
                                    </div>

                                    {selectedEngine && selectedEngine.voices.length === 0 && (
                                        <p className="rounded-md border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-300">
                                            {t('tts.no_voices')} {t('tts.no_voices_hint')}
                                        </p>
                                    )}

                                    {/* Voz de referência opcional: troca o timbre do áudio
                                        gerado (modo híbrido TTS + STS ativo) */}
                                    {hybrid.enabled && (
                                        <div className="flex flex-col gap-1">
                                            <span className="text-xs font-medium text-gray-300">
                                                {t('tts.reference_label')}
                                            </span>
                                            <AvatarSelect
                                                id="tts-reference-select"
                                                value={referenceVoiceId}
                                                options={referenceVoices.map((voice) => ({
                                                    value: voice.id,
                                                    label: voice.name,
                                                    avatarUrl: voice.avatar_url,
                                                }))}
                                                onChange={(value) => setReferenceVoiceId(value === '' ? '' : Number(value))}
                                                emptyLabel={t('tts.reference_none')}
                                            />
                                            <p className="text-[11px] text-gray-500">
                                                {t('tts.reference_hint', {engine: hybrid.sts_label ?? ''})}
                                            </p>
                                        </div>
                                    )}

                                    <label className="flex flex-col gap-1">
                                        <span className="text-xs font-medium text-gray-300">{t('tts.text_label')}</span>
                                        <EmotionTextarea
                                            id="tts-text"
                                            value={text}
                                            onChange={setText}
                                            emotions={emotions}
                                            rows={12}
                                            maxLength={2000}
                                        />
                                        <span className="text-right text-[11px] text-gray-600">{text.length}/2000</span>
                                    </label>

                                    {error && (
                                        <p className="rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-400">
                                            {error}
                                        </p>
                                    )}

                                    <div>
                                        <button
                                            type="button"
                                            id="tts-generate"
                                            onClick={generate}
                                            disabled={generating || !engineId || voiceId === '' || !text.trim()}
                                            className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                                        >
                                            {generating ? (
                                                <>
                                                    <Loader2 size={14} className="animate-spin"/>
                                                    {t('tts.generating')}
                                                </>
                                            ) : (
                                                <>
                                                    <Plus size={14}/>
                                                    {t('tts.generate_button')}
                                                </>
                                            )}
                                        </button>
                                    </div>
                                </div>
                            </section>

                            <section className="mt-6 rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                                <h3 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-400">
                                    <Mic size={16} className="text-sky-400"/>
                                    {t('tts.generated_title')}
                                </h3>
                                <p className="mt-1 text-[11px] text-gray-600">{t('tts.generated_hint')}</p>

                                {generated.length === 0 ? (
                                    <p className="mt-4 text-sm text-gray-500">{t('tts.empty')}</p>
                                ) : (
                                    <ul id="tts-generated-list" className="mt-4 flex flex-col gap-2">
                                        {generated.map((audio) => (
                                            <li
                                                key={audio.id}
                                                onContextMenu={(event) => openContextMenu(event, audio)}
                                                className="flex items-center justify-between gap-3 rounded-lg border border-white/10 bg-gray-900/60 px-4 py-2.5"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-medium text-white">
                                                        {audio.filename}
                                                    </p>
                                                    <div className="flex items-center gap-2 text-xs text-gray-500">
                                                        <p className="min-w-0 truncate">
                                                            {[
                                                                audio.engineLabel,
                                                                audio.voiceName,
                                                                audio.referenceName ? t('tts.reference_badge', {name: audio.referenceName}) : null,
                                                            ].filter(Boolean).join(' · ')}
                                                        </p>
                                                        <span className="ml-auto shrink-0">
                                                            {formatDateTime(audio.createdAt)}
                                                        </span>
                                                    </div>
                                                    {audio.saves.length > 0 && (
                                                        <div className="mt-1.5 flex flex-wrap gap-1.5">
                                                            {audio.saves.map((save) => (
                                                                <span
                                                                    key={`${save.bookId}-${save.title}`}
                                                                    className="inline-flex max-w-full items-center gap-1 rounded-full bg-emerald-500/15 px-2 py-0.5 text-[11px] text-emerald-300"
                                                                    title={save.title}
                                                                >
                                                                    <BookOpen size={10} className="shrink-0"/>
                                                                    <span className="truncate">
                                                                        {save.title} · {save.bookName}
                                                                    </span>
                                                                </span>
                                                            ))}
                                                        </div>
                                                    )}
                                                </div>
                                                <div className="flex shrink-0 items-center gap-1">
                                                    <button
                                                        type="button"
                                                        onClick={() => togglePlay(audio)}
                                                        className="flex h-8 w-8 items-center justify-center rounded-full text-gray-300 transition hover:bg-white/10 hover:text-white"
                                                        title={playingId === audio.id ? t('tts.stop') : t('tts.listen')}
                                                    >
                                                        {playingId === audio.id ? (
                                                            <Pause size={14}/>
                                                        ) : (
                                                            <Play size={14} className="ml-0.5"/>
                                                        )}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => download(audio)}
                                                        className="flex h-8 w-8 items-center justify-center rounded-full text-gray-300 transition hover:bg-white/10 hover:text-white"
                                                        title={t('tts.download')}
                                                    >
                                                        <Download size={14}/>
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            if (playingId === audio.id) stopAudio();
                                                            setGenerated((prev) => prev.filter((item) => item.id !== audio.id));
                                                        }}
                                                        className="flex h-8 w-8 items-center justify-center rounded-full text-gray-500 transition hover:bg-red-500/10 hover:text-red-400"
                                                        title={t('tts.remove_audio')}
                                                    >
                                                        <Trash2 size={14}/>
                                                    </button>
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>
                        </>
                    )}
                </div>
            </div>

            {/* Modal bloqueante: progresso da geração (etapas condicionais —
                ejeção/carga do motor, TTS e STS só aparecem quando precisam) */}
            {genProgress && (
                <GenerationStepsModal
                    show
                    steps={buildModalSteps(genProgress, t)}
                    error={genProgress.error}
                    onErrorDismiss={() => {
                        setGenProgress(null);
                        refreshEngineStatuses();
                    }}
                />
            )}

            {/* Menu de contexto + modais do fluxo "salvar em livro" */}
            <SaveToBookModals
                contextMenu={contextMenu}
                books={books ?? []}
                onCloseContextMenu={() => setContextMenu(null)}
                onPickBook={(audio, book) => {
                    setContextMenu(null);
                    setSaveTarget({audio, book});
                    setSaveTitle(audio.filename.replace(/\.[^.]+$/, ''));
                    setSaveError(null);
                }}
                onNewBook={(audio) => {
                    setContextMenu(null);
                    setNewBookForSave(audio);
                    setNewBookSaveName('');
                    setNewBookSaveError(null);
                }}
                newBookForSave={newBookForSave}
                newBookSaveName={newBookSaveName}
                onNewBookSaveNameChange={setNewBookSaveName}
                newBookSaveError={newBookSaveError}
                onSubmitNewBookForSave={() => void submitNewBookForSave()}
                onCloseNewBookForSave={() => setNewBookForSave(null)}
                saveTarget={saveTarget}
                saveTitle={saveTitle}
                onSaveTitleChange={setSaveTitle}
                saveError={saveError}
                onSubmitSave={() => void submitSaveToBook()}
                onCloseSave={() => setSaveTarget(null)}
                saving={saving}
            />
        </AppLayout>
    );
}
