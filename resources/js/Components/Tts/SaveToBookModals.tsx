import Modal from '@/Components/Modal';
import type {GeneratedAudio, TtsBookEntry} from '@/Components/Tts/ttsTypes';
import {BookOpen, Loader2, Music, Plus} from 'lucide-react';
import {useTranslation} from 'react-i18next';

export interface SaveContextMenu {
    x: number;
    y: number;
    audio: GeneratedAudio;
}

interface SaveToBookModalsProps {
    /** Menu de contexto do item gerado (botão direito). */
    contextMenu: SaveContextMenu | null;
    books: TtsBookEntry[];
    onCloseContextMenu: () => void;
    /** Escolheu um livro existente para salvar o áudio. */
    onPickBook: (audio: GeneratedAudio, book: TtsBookEntry) => void;
    /** Opção "criar novo livro" com o áudio anexado. */
    onNewBook: (audio: GeneratedAudio) => void;
    /** Modal do novo livro (cria e segue para o salvamento). */
    newBookForSave: GeneratedAudio | null;
    newBookSaveName: string;
    onNewBookSaveNameChange: (name: string) => void;
    newBookSaveError: string | null;
    onSubmitNewBookForSave: () => void;
    onCloseNewBookForSave: () => void;
    /** Modal do título do áudio no livro de destino. */
    saveTarget: { audio: GeneratedAudio; book: TtsBookEntry } | null;
    saveTitle: string;
    onSaveTitleChange: (title: string) => void;
    saveError: string | null;
    onSubmitSave: () => void;
    onCloseSave: () => void;
    saving: boolean;
}

/**
 * Fluxo "salvar áudio gerado em um livro": menu de contexto com os livros
 * existentes, modal de criação de livro novo e modal do título do áudio.
 */
export default function SaveToBookModals({
    contextMenu,
    books,
    onCloseContextMenu,
    onPickBook,
    onNewBook,
    newBookForSave,
    newBookSaveName,
    onNewBookSaveNameChange,
    newBookSaveError,
    onSubmitNewBookForSave,
    onCloseNewBookForSave,
    saveTarget,
    saveTitle,
    onSaveTitleChange,
    saveError,
    onSubmitSave,
    onCloseSave,
    saving,
}: SaveToBookModalsProps) {
    const {t} = useTranslation();

    return (
        <>
            {/* Menu de contexto: salvar o áudio em um livro */}
            {contextMenu && (
                <div
                    className="fixed z-50 w-52 overflow-hidden rounded-md border border-white/10 bg-gray-900 py-1 shadow-lg"
                    style={{
                        left: Math.min(contextMenu.x, window.innerWidth - 220),
                        top: Math.min(contextMenu.y, window.innerHeight - 200),
                    }}
                    onClick={(e) => e.stopPropagation()}
                >
                    <p className="px-3 py-1.5 text-[10px] font-semibold uppercase tracking-wide text-gray-500">
                        {t('tts.save_to_book')}
                    </p>
                    {books.length === 0 && (
                        <p className="px-3 pb-1 text-xs text-gray-600">{t('tts.books_none')}</p>
                    )}
                    {books.map((book) => (
                        <button
                            key={book.id}
                            type="button"
                            onClick={() => onPickBook(contextMenu.audio, book)}
                            className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-300 transition hover:bg-white/10 hover:text-white"
                        >
                            <BookOpen size={13} className="shrink-0 text-sky-400"/>
                            <span className="truncate">{book.name}</span>
                        </button>
                    ))}
                    <button
                        type="button"
                        onClick={() => onNewBook(contextMenu.audio)}
                        className="flex w-full items-center gap-2 border-t border-white/10 px-3 py-2 text-left text-sm text-emerald-400 transition hover:bg-emerald-500/10"
                    >
                        <Plus size={13}/>
                        {t('tts.save_new_book')}
                    </button>
                </div>
            )}

            {/* Modal: novo livro para salvar o áudio */}
            <Modal show={newBookForSave !== null} onClose={onCloseNewBookForSave} maxWidth="sm" dark>
                <div id="tts-new-book-save-modal" className="p-6">
                    <h3 className="flex items-center gap-2 text-base font-semibold text-white">
                        <BookOpen size={18} className="text-emerald-400"/>
                        {t('tts.save_new_book')}
                    </h3>
                    <label className="mt-4 block">
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('tts.books_new_placeholder')}
                        </span>
                        <input
                            id="tts-save-new-book-name"
                            type="text"
                            value={newBookSaveName}
                            onChange={(e) => onNewBookSaveNameChange(e.target.value)}
                            onKeyDown={(e) => e.key === 'Enter' && void onSubmitNewBookForSave()}
                            maxLength={120}
                            autoFocus
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        />
                    </label>
                    {newBookSaveError && (
                        <p className="mt-2 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-300">
                            {newBookSaveError}
                        </p>
                    )}
                    <div className="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={onCloseNewBookForSave}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                        >
                            {t('tts.cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={() => void onSubmitNewBookForSave()}
                            disabled={saving || newBookSaveName.trim() === ''}
                            className="rounded-md bg-emerald-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-emerald-400 disabled:opacity-50"
                        >
                            {saving ? t('tts.saving') : t('tts.continue')}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Modal: descrição do áudio ao salvar no livro */}
            <Modal show={saveTarget !== null} onClose={onCloseSave} maxWidth="sm" dark>
                <div id="tts-save-modal" className="p-6">
                    <h3 className="flex items-center gap-2 text-base font-semibold text-white">
                        <Music size={18} className="text-sky-400"/>
                        {t('tts.save_modal_title', {book: saveTarget?.book.name ?? ''})}
                    </h3>
                    <label className="mt-4 block">
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('tts.save_title_label')}
                        </span>
                        <input
                            id="tts-save-title"
                            type="text"
                            value={saveTitle}
                            onChange={(e) => onSaveTitleChange(e.target.value)}
                            onKeyDown={(e) => e.key === 'Enter' && void onSubmitSave()}
                            maxLength={200}
                            autoFocus
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        />
                    </label>
                    {saveError && (
                        <p className="mt-2 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-300">
                            {saveError}
                        </p>
                    )}
                    <div className="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={onCloseSave}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                        >
                            {t('tts.cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={() => void onSubmitSave()}
                            disabled={saving || saveTitle.trim() === ''}
                            className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:opacity-50"
                        >
                            {saving && <Loader2 size={13} className="animate-spin"/>}
                            {saving ? t('tts.saving') : t('tts.save_confirm')}
                        </button>
                    </div>
                </div>
            </Modal>
        </>
    );
}
