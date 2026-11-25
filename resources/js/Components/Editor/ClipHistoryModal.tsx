import Modal from '@/Components/Modal';
import { History, Loader2, Pause, Play } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

export interface ClipAudioEntry {
    id: number | null;
    content: string | null;
    content_clean: string | null;
    media_path: string | null;
    voice_name: string | null;
    voice_avatar_url: string | null;
    generated_at: string | null;
    is_current: boolean;
}

interface ClipHistoryModalProps {
    show: boolean;
    clipId: number | null;
    project: { id: number };
    chapter: { id: number };
    trackId: number | null;
    onClose: () => void;
}

function formatDateTime(iso: string | null): string {
    if (!iso) return '';
    return new Date(iso).toLocaleString('pt-BR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function EntryCard({
    entry,
    label,
    selected,
    onSelect,
    playing,
    onTogglePlay,
}: {
    entry: ClipAudioEntry;
    label: string;
    selected: boolean;
    onSelect: () => void;
    playing: boolean;
    onTogglePlay: () => void;
}) {
    const { t } = useTranslation('translation', {keyPrefix: 'clip_history'});

    return (
        <div
            onClick={onSelect}
            className={`group relative flex cursor-pointer items-start gap-3 rounded-2xl border px-3.5 py-3 transition-colors hover:border-white/10 hover:bg-white/5 ${
                selected ? 'border-sky-400 bg-sky-500/10 ring-2 ring-sky-400' : 'border-transparent bg-gray-900/50'
            }`}
        >
            <div className="relative h-12 w-12 shrink-0">
                {entry.voice_avatar_url ? (
                    <img
                        src={entry.voice_avatar_url}
                        alt={entry.voice_name ?? ''}
                        className="h-full w-full rounded-full object-cover"
                    />
                ) : (
                    <span className="flex h-full w-full items-center justify-center rounded-full bg-sky-500/20 text-sm font-semibold text-sky-400">
                        {(entry.voice_name ?? '?').slice(0, 1).toUpperCase()}
                    </span>
                )}
                {entry.media_path && (
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            onTogglePlay();
                        }}
                        className="absolute inset-0 flex items-center justify-center rounded-full bg-black/40 text-white transition-opacity focus:outline-none md:opacity-0 md:group-hover:opacity-100"
                        aria-label={playing ? t('pause_audio') : t('play_audio')}
                    >
                        {playing ? (
                            <Pause size={14} />
                        ) : (
                            <Play size={14} className="ml-0.5" />
                        )}
                    </button>
                )}
            </div>
            <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                <div className="flex items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <span className="name-of-voice-cloned min-w-0 truncate text-left text-sm font-medium text-white">
                            {entry.voice_name ?? t('unknown_speaker')}
                        </span>
                        {label && (
                            <span className="shrink-0 rounded bg-sky-500/20 px-1.5 py-0.5 text-[10px] font-medium uppercase leading-none text-sky-400">
                                {label}
                            </span>
                        )}
                    </div>
                    <span className="shrink-0 text-xs text-gray-500">
                        {t('created_at', { date: formatDateTime(entry.generated_at) })}
                    </span>
                </div>
                <p className="truncate text-xs text-gray-500">
                    {entry.content_clean || '\u00A0'}
                </p>
                {/* Nome do arquivo (pedido do dono, 25/11/2026): identifica a
                versão de áudio no histórico — a timeline não mostra o nome */}
                {entry.media_path && (
                    <p
                        className="truncate font-mono text-[10px] text-gray-600"
                        title={entry.media_path}
                    >
                        {entry.media_path.split('/').pop()}
                    </p>
                )}
            </div>
        </div>
    );
}

export default function ClipHistoryModal({
    show,
    clipId,
    project,
    chapter,
    trackId,
    onClose,
}: ClipHistoryModalProps) {
    const { t } = useTranslation('translation', {keyPrefix: 'clip_history'});
    const [loading, setLoading] = useState(false);
    const [current, setCurrent] = useState<ClipAudioEntry | null>(null);
    const [history, setHistory] = useState<ClipAudioEntry[]>([]);
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [playingPath, setPlayingPath] = useState<string | null>(null);
    const [applying, setApplying] = useState(false);
    const audioRef = useRef<HTMLAudioElement | null>(null);

    useEffect(() => {
        if (!show || clipId === null || trackId === null) return;
        setLoading(true);
        setSelectedId(null);
        audioRef.current?.pause();
        setPlayingPath(null);

        fetch(
            route('clips.history', [project.id, chapter.id, trackId, clipId]),
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            },
        )
            .then((r) => {
                if (!r.ok) throw new Error();
                return r.json();
            })
            .then((data) => {
                setCurrent(data.current ?? null);
                setHistory(data.history ?? []);
            })
            .catch(() => {
                setCurrent(null);
                setHistory([]);
            })
            .finally(() => setLoading(false));
    }, [show, clipId, trackId, project.id, chapter.id]);

    const stopAudio = () => {
        audioRef.current?.pause();
        setPlayingPath(null);
    };

    const togglePlay = (path: string) => {
        if (playingPath === path) {
            stopAudio();
            return;
        }
        audioRef.current?.pause();
        const audio = new Audio(`/storage/${path}`);
        audio.onended = () => setPlayingPath(null);
        audioRef.current = audio;
        void audio.play().catch(() => setPlayingPath(null));
        setPlayingPath(path);
    };

    const useSelected = () => {
        if (selectedId === null || clipId === null || trackId === null || applying) return;
        setApplying(true);
        stopAudio();

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = route('clips.history.use', [
            project.id,
            chapter.id,
            trackId,
            clipId,
            selectedId,
        ]);
        const csrf = document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute('content');
        if (csrf) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = '_token';
            input.value = csrf;
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    };

    const selected = history.find((h) => h.id === selectedId) ?? null;

    return (
        <Modal show={show} onClose={onClose} maxWidth="full" dark style={{ width: '75vw', maxWidth: '75vw' }}>
            <div style={{ height: '75vh' }} className="flex flex-col p-6">
                <div className="flex items-center justify-between border-b border-white/10 pb-4">
                    <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                        <History size={20} className="text-sky-400" />
                        {t('title')}
                    </h2>
                    <span className="text-xs text-gray-500">
                        {t('versions_count', { count: history.length })}
                    </span>
                </div>

                <div className="mt-4 min-h-0 flex-1 space-y-2 overflow-y-auto pr-1">
                    {loading && (
                        <div className="flex items-center justify-center gap-2 py-10 text-sm text-gray-500">
                            <Loader2 size={20} className="animate-spin" />
                            {t('loading_history')}
                        </div>
                    )}

                    {!loading && current && (
                        <EntryCard
                            entry={current}
                            label={t('current')}
                            selected={false}
                            onSelect={() => {}}
                            playing={playingPath === current.media_path}
                            onTogglePlay={() =>
                                current.media_path && togglePlay(current.media_path)
                            }
                        />
                    )}

                    {!loading && history.length === 0 && (
                        <div className="flex flex-col items-center gap-2 py-10 text-center text-sm text-gray-500">
                            <History size={32} className="text-gray-700" />
                            {t('empty_history')}
                        </div>
                    )}

                    {!loading &&
                        history.map((entry) => (
                            <EntryCard
                                key={entry.id}
                                entry={entry}
                                label=""
                                selected={selectedId === entry.id}
                                onSelect={() => setSelectedId(entry.id)}
                                playing={playingPath === entry.media_path}
                                onTogglePlay={() =>
                                    entry.media_path && togglePlay(entry.media_path)
                                }
                            />
                        ))}
                </div>

                <div className="mt-6 flex items-center justify-between border-t border-white/10 pt-4">
                    <span className="text-xs text-gray-500">
                        {selected
                            ? t('selected', { name: selected.voice_name ?? t('speaker') })
                            : t('select_version')}
                    </span>
                    <div className="flex gap-3">
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={applying}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {t('cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={useSelected}
                            disabled={selectedId === null || applying}
                            className="rounded-md bg-sky-500 px-6 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {applying ? t('applying') : t('use')}
                        </button>
                    </div>
                </div>
            </div>
        </Modal>
    );
}
