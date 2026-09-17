import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import type {ChapterRef} from '@/Components/Editor/editorTypes';
import {Link, useForm} from '@inertiajs/react';
import {
    Captions,
    ChevronLeft,
    ChevronRight,
    FileAudio,
    FileVideo,
    Film,
    ListVideo,
    Loader2,
    Plus,
    Redo2,
    Undo2,
    X,
} from 'lucide-react';
import {useState} from 'react';
import {useTranslation} from 'react-i18next';

interface EditorHeaderProps {
    project: {id: number; name: string};
    chapter: {id: number; name: string; audio_url: string | null};
    chapters: ChapterRef[];
    previousChapter: ChapterRef | null;
    nextChapter: ChapterRef | null;
    dirty: boolean;
    lastSavedAt: string | null;
    transcribing: boolean;
    onOpenTranscribe: () => void;
    mixingDown: boolean;
    onMixdown: () => void;
    videoExportActive: boolean;
    onExportVideo: () => void;
    hasVideo: boolean;
    canUndo: boolean;
    canRedo: boolean;
    onUndo: () => void;
    onRedo: () => void;
}

/**
 * Header do editor: volta para projetos, navegação anterior/próximo +
 * dropdown de capítulos (com modal de nova dublagem), indicador de autosave
 * e as ações globais — transcrever, mixdown, exportar vídeo, undo/redo.
 */
export default function EditorHeader({
    project,
    chapter,
    chapters,
    previousChapter,
    nextChapter,
    dirty,
    lastSavedAt,
    transcribing,
    onOpenTranscribe,
    mixingDown,
    onMixdown,
    videoExportActive,
    onExportVideo,
    hasVideo,
    canUndo,
    canRedo,
    onUndo,
    onRedo,
}: EditorHeaderProps) {
    const {t} = useTranslation();

    // ---- Dropdown de capítulos / Modal nova dublagem ----
    const [listOpen, setListOpen] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const {
        data: newChapter,
        setData: setNewChapter,
        post: postNewChapter,
        processing: creating,
        errors: chapterErrors,
        reset: resetNewChapter,
        clearErrors: clearChapterErrors,
    } = useForm<{ name: string }>({ name: '' });

    const submitNewChapter = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        void postNewChapter(route('chapters.store', project.id), {
            onSuccess: () => {
                setModalOpen(false);
                resetNewChapter();
            },
        });
    };

    return (
        <header className="flex h-14 shrink-0 items-center gap-3 border-b border-white/10 bg-gray-900 px-4 py-2">
            <Link
                href={route('projects.index')}
                className="text-gray-400 transition hover:text-white"
                title={t('editor.header.back_to_projects')}
            >
                <Film size={20} />
            </Link>

            <div id="editor-chapter-nav" className="relative flex items-center gap-1">
                {previousChapter ? (
                    <Link
                        href={route('editor.show', [project.id, previousChapter.id])}
                        className="rounded-md p-1.5 text-gray-400 transition hover:bg-white/5 hover:text-white"
                        title={t('editor.header.prev_chapter', {name: previousChapter.name})}
                    >
                        <ChevronLeft size={20} />
                    </Link>
                ) : (
                    <span className="p-1.5 text-gray-600">
                        <ChevronLeft size={20} />
                    </span>
                )}

                <span className="min-w-32 text-center font-semibold">
                    {chapter.name}
                </span>

                {nextChapter ? (
                    <Link
                        href={route('editor.show', [project.id, nextChapter.id])}
                        className="rounded-md p-1.5 text-gray-400 transition hover:bg-white/5 hover:text-white"
                        title={t('editor.header.next_chapter', {name: nextChapter.name})}
                    >
                        <ChevronRight size={20} />
                    </Link>
                ) : (
                    <span className="p-1.5 text-gray-600">
                        <ChevronRight size={20} />
                    </span>
                )}

                <div
                    onClick={() => setListOpen((v) => !v)}
                    className="relative ml-1 cursor-pointer rounded-md p-1.5 text-gray-400 transition hover:bg-white/5 hover:text-white"
                    title={t('editor.header.list_chapters')}
                >
                    <ListVideo size={20} />

                    {listOpen && (
                        <>
                        <div
                            id="editor-chapter-list-overlay"
                            className="fixed inset-0 z-10"
                            onClick={(e) => {
                                e.stopPropagation();
                                setListOpen(false);
                            }}
                        />
                        <div
                            id="editor-chapter-list"
                            onClick={(e) => e.stopPropagation()}
                            className="absolute top-full right-0 mt-2 rounded-lg border border-white/10 bg-gray-800 py-2 shadow-xl"
                            style={{ minWidth: 300, zIndex: 9999, left: 0 }}
                        >
                            <div id="editor-chapter-list-title" className="px-3 mb-4 text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('editor.header.chapters')}
                            </div>
                            <div id="editor-chapter-list-items" className="max-h-64 overflow-y-auto">
                                {chapters.map((ch) => (
                                    <Link
                                        key={ch.id}
                                        href={route('editor.show', [project.id, ch.id])}
                                        className={`block px-3 py-2 text-sm transition hover:bg-white/5 ${
                                            ch.id === chapter.id
                                                ? 'bg-sky-500/10 text-sky-400'
                                                : 'text-gray-300'
                                        }`}
                                    >
                                        {ch.name}
                                    </Link>
                                ))}
                            </div>
                            <div id="editor-chapter-list-footer" className="mt-2 border-t border-white/10 pt-2">
                                <button
                                    onClick={() => {
                                        setListOpen(false);
                                        setModalOpen(true);
                                    }}
                                    className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-sky-400 transition hover:bg-white/5"
                                >
                                    <Plus size={16} />
                                    {t('editor.new_chapter.title')}
                                </button>
                            </div>
                        </div>
                        </>
                    )}
                </div>
            </div>

            <span className="ml-auto hidden text-xs text-gray-500 sm:block">
                <span className="mr-4">
                    {dirty ? (
                        <span className="text-amber-400">
                            {t('editor.autosave.unsaved')}
                        </span>
                    ) : lastSavedAt ? (
                        <span className="text-gray-600">
                            {t('editor.autosave.saved_at', {time: lastSavedAt})}
                        </span>
                    ) : null}
                </span>
                {project.name}
            </span>

            <div id="editor-undo-redo" className="ml-auto flex items-center gap-1 sm:ml-2">
                <button
                    onClick={onOpenTranscribe}
                    disabled={transcribing || !chapter.audio_url}
                    className={`mr-2 flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium transition ${
                        transcribing || !chapter.audio_url
                            ? 'cursor-not-allowed text-gray-600'
                            : 'text-sky-400 hover:bg-sky-500/10'
                    }`}
                    title={
                        chapter.audio_url
                            ? t('editor.transcribe.tooltip')
                            : t('editor.transcribe.tooltip_no_audio')
                    }
                >
                    {transcribing ? (
                        <Loader2 size={14} className="animate-spin"/>
                    ) : (
                        <Captions size={14}/>
                    )}
                    {transcribing ? t('editor.transcribe.button_transcribing') : t('editor.transcribe.button')}
                </button>
                <button
                    onClick={onMixdown}
                    disabled={mixingDown}
                    className={`mr-2 flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium transition ${
                        mixingDown
                            ? 'cursor-not-allowed text-gray-600'
                            : 'text-emerald-400 hover:bg-emerald-500/10'
                    }`}
                    title={t('editor.mixdown.tooltip')}
                >
                    {mixingDown ? (
                        <Loader2 size={14} className="animate-spin" />
                    ) : (
                        <FileAudio size={14} />
                    )}
                    {mixingDown ? t('editor.mixdown.button_mixing') : t('editor.mixdown.button')}
                </button>
                {hasVideo && (
                    <button
                        onClick={onExportVideo}
                        disabled={videoExportActive}
                        className={`mr-2 flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium transition ${
                            videoExportActive
                                ? 'cursor-not-allowed text-gray-600'
                                : 'text-sky-400 hover:bg-sky-500/10'
                        }`}
                        title={t('editor.video_export.tooltip')}
                    >
                        {videoExportActive ? (
                            <Loader2 size={14} className="animate-spin" />
                        ) : (
                            <FileVideo size={14} />
                        )}
                        {videoExportActive
                            ? t('editor.video_export.button_exporting')
                            : t('editor.video_export.button')}
                    </button>
                )}
                <button
                    onClick={onUndo}
                    disabled={!canUndo}
                    className={`rounded-md p-1.5 transition ${
                        canUndo
                            ? 'text-gray-400 hover:bg-white/5 hover:text-white'
                            : 'cursor-not-allowed text-gray-700'
                    }`}
                    title={t('editor.undo_redo.undo_tooltip')}
                >
                    <Undo2 size={18} />
                </button>
                <button
                    onClick={onRedo}
                    disabled={!canRedo}
                    className={`rounded-md p-1.5 transition ${
                        canRedo
                            ? 'text-gray-400 hover:bg-white/5 hover:text-white'
                            : 'cursor-not-allowed text-gray-700'
                    }`}
                    title={t('editor.undo_redo.redo_tooltip')}
                >
                    <Redo2 size={18} />
                </button>
            </div>

            {/* Modal: Nova Dublagem */}
            <Modal
                show={modalOpen}
                onClose={() => {
                    setModalOpen(false);
                    resetNewChapter();
                    clearChapterErrors();
                }}
                maxWidth="md"
                dark
            >
                <form onSubmit={submitNewChapter} className="p-6">
                    <div id="new-chapter-modal-header" className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold">
                            {t('editor.new_chapter.title')}
                        </h2>
                        <button
                            type="button"
                            onClick={() => setModalOpen(false)}
                            className="text-gray-400 hover:text-white"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    <div id="new-chapter-modal-field">
                        <InputLabel htmlFor="chapter-name" value={t('editor.new_chapter.name_label')} />
                        <TextInput
                            id="chapter-name"
                            type="text"
                            value={newChapter.name}
                            onChange={(e) => setNewChapter('name', e.target.value)}
                            className="mt-1 block w-full"
                            placeholder={t('editor.new_chapter.name_placeholder')}
                            required
                        />
                        <InputError message={chapterErrors.name} className="mt-2" />
                    </div>

                    <div id="new-chapter-modal-actions" className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setModalOpen(false)}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {t('editor.new_chapter.cancel')}
                        </button>
                        <PrimaryButton disabled={creating}>
                            {creating ? t('editor.new_chapter.creating') : t('editor.new_chapter.create')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>
        </header>
    );
}
