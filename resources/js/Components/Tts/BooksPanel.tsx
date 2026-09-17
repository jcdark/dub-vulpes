import type {BookAudioEntry, TtsBookEntry} from '@/Components/Tts/ttsTypes';
import {BookOpen, Download, GripVertical, Library, Loader2, Pause, Play, Trash2} from 'lucide-react';
import {useState} from 'react';
import {useTranslation} from 'react-i18next';

interface BooksPanelProps {
    selectedBook: TtsBookEntry | null;
    bookAudios: BookAudioEntry[] | null;
    loading: boolean;
    exporting: boolean;
    /** Id do áudio em reprodução (para alternar play/pause). */
    playingAudioId: number | null;
    onExport: (book: TtsBookEntry) => void;
    onDeleteBook: (book: TtsBookEntry) => void;
    onTogglePlay: (audio: BookAudioEntry) => void;
    onDownload: (audio: BookAudioEntry) => void;
    onDeleteAudio: (audio: BookAudioEntry) => void;
    /** Drag-drop concluído: move o áudio arrastado e persiste a nova ordem. */
    onReorder: (draggedId: number, targetId: number) => void;
}

/**
 * Painel "Livros" da tela TTS: áudios salvos do livro selecionado, com
 * ordenação por drag-drop (estado de arraste é interno ao painel).
 */
export default function BooksPanel({
    selectedBook,
    bookAudios,
    loading,
    exporting,
    playingAudioId,
    onExport,
    onDeleteBook,
    onTogglePlay,
    onDownload,
    onDeleteAudio,
    onReorder,
}: BooksPanelProps) {
    const {t} = useTranslation();
    const [dragAudioId, setDragAudioId] = useState<number | null>(null);
    const [dropTargetId, setDropTargetId] = useState<number | null>(null);

    return (
        <section id="tts-books-panel" className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
            {selectedBook === null ? (
                <div className="py-10 text-center">
                    <Library size={28} className="mx-auto text-gray-600"/>
                    <p className="mt-3 text-sm text-gray-500">{t('tts.books_pick')}</p>
                </div>
            ) : (
                <>
                    <div className="mb-4 flex items-center justify-between gap-3">
                        <div className="min-w-0">
                            <h3 className="flex items-center gap-2 text-base font-semibold text-white">
                                <BookOpen size={16} className="text-sky-400"/>
                                {selectedBook.name}
                            </h3>
                            <p className="text-xs text-gray-500">
                                {t('tts.books_audios_count', {count: selectedBook.audios_count})}
                                {bookAudios !== null && bookAudios.length > 1 && (
                                                                    <span className="ml-1 text-gray-600">· {t('tts.reorder_hint')}</span>
                                )}
                            </p>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <button
                                type="button"
                                id="tts-export-book"
                                onClick={() => onExport(selectedBook)}
                                disabled={exporting || selectedBook.audios_count === 0}
                                className="inline-flex items-center gap-1.5 rounded-md bg-emerald-500 px-3 py-1.5 text-xs font-semibold text-gray-950 transition hover:bg-emerald-400 disabled:cursor-not-allowed disabled:opacity-50"
                                title={t('tts.export_hint')}
                            >
                                {exporting ? (
                                    <Loader2 size={13} className="animate-spin"/>
                                ) : (
                                    <Download size={13}/>
                                )}
                                {exporting ? t('tts.exporting') : t('tts.export_book')}
                            </button>
                            <button
                                type="button"
                                onClick={() => onDeleteBook(selectedBook)}
                                className="flex shrink-0 items-center gap-1.5 rounded-md border border-red-500/30 px-3 py-1.5 text-xs text-red-400 transition hover:bg-red-500/10"
                            >
                                <Trash2 size={13}/>
                                {t('tts.books_delete')}
                            </button>
                        </div>
                    </div>

                    {loading || bookAudios === null ? (
                        <p className="flex items-center justify-center gap-2 py-8 text-sm text-gray-500">
                            <Loader2 size={14} className="animate-spin"/>
                            {t('tts.books_loading')}
                        </p>
                    ) : bookAudios.length === 0 ? (
                        <p className="py-8 text-center text-sm text-gray-500">
                            {t('tts.books_audios_empty')}
                        </p>
                    ) : (
                        <ul id="tts-book-audios" className="flex flex-col gap-2">
                            {bookAudios.map((audio) => (
                                <li
                                    key={audio.id}
                                    draggable
                                    onDragStart={(event) => {
                                        setDragAudioId(audio.id);
                                        event.dataTransfer.effectAllowed = 'move';
                                        event.dataTransfer.setData('text/plain', String(audio.id));
                                    }}
                                    onDragOver={(event) => {
                                        event.preventDefault();
                                        setDropTargetId(audio.id);
                                    }}
                                    onDragLeave={() => setDropTargetId((id) => id === audio.id ? null : id)}
                                    onDrop={(event) => {
                                        event.preventDefault();
                                        const dragged = dragAudioId;
                                        setDragAudioId(null);
                                        setDropTargetId(null);
                                        if (dragged !== null) onReorder(dragged, audio.id);
                                    }}
                                    onDragEnd={() => {
                                        setDragAudioId(null);
                                        setDropTargetId(null);
                                    }}
                                    className={`flex items-center justify-between gap-3 rounded-lg border bg-gray-900/60 px-4 py-2.5 transition ${
                                        dropTargetId === audio.id && dragAudioId !== null && dragAudioId !== audio.id
                                            ? 'border-sky-400/60 bg-sky-500/5'
                                            : 'border-white/10'
                                    } ${dragAudioId === audio.id ? 'opacity-50' : ''}`}
                                >
                                    <div className="flex min-w-0 items-center gap-2.5">
                                        <GripVertical
                                            size={14}
                                            className="shrink-0 cursor-grab text-gray-600"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => onTogglePlay(audio)}
                                            className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-sky-500/15 text-sky-300 transition hover:bg-sky-500/25"
                                        >
                                            {playingAudioId === audio.id ? (
                                                <Pause size={14}/>
                                            ) : (
                                                <Play size={14} className="ml-0.5"/>
                                            )}
                                        </button>
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-medium text-white">{audio.title}</p>
                                            <p className="truncate text-xs text-gray-500">
                                                {[
                                                    audio.engine,
                                                    audio.voice_name,
                                                    audio.reference_name,
                                                ].filter(Boolean).join(' · ')}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-1">
                                        <button
                                            type="button"
                                            onClick={() => onDownload(audio)}
                                            className="flex h-8 w-8 items-center justify-center rounded-full text-gray-300 transition hover:bg-white/10 hover:text-white"
                                            title={t('tts.download')}
                                        >
                                            <Download size={14}/>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => onDeleteAudio(audio)}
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
                </>
            )}
        </section>
    );
}
