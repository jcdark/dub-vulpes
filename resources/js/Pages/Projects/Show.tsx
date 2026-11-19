import AppLayout from '@/Layouts/AppLayout';
import { appConfirm } from '@/Components/Dialog';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import ContextMenu, { ContextMenuItem } from '@/Components/Editor/ContextMenu';
import {
    DndContext,
    DragEndEvent,
    PointerSensor,
    closestCenter,
    useSensor,
    useSensors,
} from '@dnd-kit/core';
import {
    SortableContext,
    arrayMove,
    rectSortingStrategy,
    useSortable,
} from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import { AudioLines, Captions, CloudUpload, Film, Mic, Music, Pencil, Plus, Trash2, X } from 'lucide-react';
import { router } from '@inertiajs/react';
import {
    FormEvent,
    MouseEvent as ReactMouseEvent,
    PointerEvent as ReactPointerEvent,
    useEffect,
    useRef,
    useState,
} from 'react';
import { useTranslation } from 'react-i18next';

interface Chapter {
    id: number;
    name: string;
    duration_seconds: number;
    created_at: string;
    /** Total de itens da legenda (linhas/blocos de diálogo) da dublagem. */
    subtitle_lines?: number;
    /** Total de blocos de áudio gerados (clips com arquivo pronto). */
    audio_clips?: number;
}

interface Props {
    project: {
        id: number;
        name: string;
        description: string | null;
        cover_path: string | null;
        cover_url: string | null;
        drive_linked: boolean;
    };
    chapters: Chapter[];
    voices: { id: number; name: string; avatar_url: string | null }[];
    // Módulo de músicas (docs/MODULO_MUSICAS): canções irmãs dos capítulos
    songs: {
        id: number;
        name: string;
        duration_seconds: number | null;
        extract_status: string;
        latest_generation?: {engine: string; status: string} | null;
        created_at: string | null;
    }[];
}

function formatDuration(seconds: number): string {
    if (!seconds) return '--:--';
    const m = Math.floor(seconds / 60);
    const s = Math.floor(seconds % 60);
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

interface SortableChapterCardProps {
    chapter: Chapter;
    projectId: number;
    onContextMenu: (chapter: Chapter, e: ReactMouseEvent<HTMLElement>) => void;
}

function SortableChapterCard({ chapter, projectId, onContextMenu }: SortableChapterCardProps) {
    const { t } = useTranslation();
    const {
        attributes,
        listeners,
        setNodeRef,
        transform,
        transition,
        isDragging,
    } = useSortable({ id: chapter.id });

    const movedRef = useRef(false);
    const [pressing, setPressing] = useState(false);

    useEffect(() => {
        if (isDragging) movedRef.current = true;
    }, [isDragging]);

    const handlePointerDown = (e: ReactPointerEvent<Element>) => {
        setPressing(true);
        listeners?.onPointerDown?.(e);
    };

    const handleClick = (e: ReactMouseEvent<Element>) => {
        // O drag termina com um click no mesmo elemento; engole o evento
        // para não navegar para o editor após arrastar o card
        if (movedRef.current) {
            e.preventDefault();
            e.stopPropagation();
            movedRef.current = false;
        }
        setPressing(false);
    };

    return (
        <Link
            href={route('editor.show', [projectId, chapter.id])}
            onContextMenu={(e) => onContextMenu(chapter, e)}
            onClick={handleClick}
            onPointerDown={handlePointerDown}
            onPointerUp={() => setPressing(false)}
            onPointerCancel={() => setPressing(false)}
            ref={setNodeRef}
            style={{
                flex: '1 1 calc(33.333% - 11px)',
                maxWidth: 'calc(33.333% - 11px)',
                transform: CSS.Transform.toString(transform),
                transition,
                zIndex: isDragging ? 40 : undefined,
                opacity: isDragging ? 0.8 : undefined,
            }}
            className={`capitulo-list group relative rounded-xl border border-white/10 bg-gray-900 p-4 transition hover:border-sky-500/50 ${
                isDragging
                    ? 'cursor-grabbing shadow-2xl'
                    : pressing
                      ? 'cursor-grabbing'
                      : 'cursor-grab'
            }`}
            {...attributes}
            {...listeners}
        >
            {/* Badges (canto superior direito): itens da legenda e blocos
                de áudio gerados, empilhados */}
            <div className="absolute right-2 top-2 z-10 flex flex-col items-end gap-1">
                <div
                    className="flex items-center gap-1 rounded-full border border-white/10 bg-gray-950/85 px-2.5 py-1 text-[11px] font-semibold text-sky-300 backdrop-blur"
                    title={t('project_card.subtitle_lines')}
                >
                    <Captions size={12} />
                    {chapter.subtitle_lines ?? 0}
                </div>
                <div
                    className="flex items-center gap-1 rounded-full border border-white/10 bg-gray-950/85 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 backdrop-blur"
                    title={t('project_card.audio_clips')}
                >
                    <AudioLines size={12} />
                    {chapter.audio_clips ?? 0}
                </div>
            </div>

            <div className="flex items-center gap-3">
                <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-sky-500/10 text-sky-400">
                    <Film size={20} />
                </span>
                <div className="min-w-0">
                    <p className="truncate font-medium text-white">
                        {chapter.name}
                    </p>
                    <p className="text-xs text-gray-500">
                        {formatDuration(chapter.duration_seconds)}
                    </p>
                </div>
            </div>
        </Link>
    );
}

export default function ProjectsShow({ project, chapters, voices, songs = [] }: Props) {
    const { t } = useTranslation();
    const { t: tMusic } = useTranslation('translation', {keyPrefix: 'music'});
    const status = usePage().props.status as string | undefined;
    const {
        data,
        setData,
        post: postChapter,
        processing,
        errors,
        reset,
        clearErrors,
    } = useForm({ name: '' });

    // Vínculo do Google Drive: sem vínculo → consentimento OAuth (o Google
    // devolve para cloud.google.callback, que cria a pasta da série e volta
    // para cá); com vínculo → confirmação para desvincular.
    const connectDrive = () => {
        window.location.href = route('projects.drive.connect', { project: project.id });
    };

    const disconnectDrive = async () => {
        const confirmed = await appConfirm(t('projects.show.drive_unlink_confirm'), {
            danger: true,
            confirmLabel: t('projects.show.drive_unlink'),
        });
        if (!confirmed) return;
        router.post(route('projects.drive.disconnect', { project: project.id }));
    };

    const [modalOpen, setModalOpen] = useState(false);
    const [chapterMenu, setChapterMenu] = useState<{
        x: number;
        y: number;
        chapter: Chapter;
    } | null>(null);
    const [confirmDelete, setConfirmDelete] = useState<Chapter | null>(null);
    const [renaming, setRenaming] = useState<Chapter | null>(null);
    const [renameValue, setRenameValue] = useState('');
    const [localChapters, setLocalChapters] = useState<Chapter[]>(chapters);

    // Módulo de músicas (S5): "Adicionar canção" pela mesma tela do projeto
    const [songModalOpen, setSongModalOpen] = useState(false);
    const [songName, setSongName] = useState('');
    const [creatingSong, setCreatingSong] = useState(false);
    const [confirmDeleteSong, setConfirmDeleteSong] = useState<Props['songs'][number] | null>(null);

    const openSongModal = () => {
        setSongModalOpen(true);
    };

    const createSong = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (!songName.trim() || creatingSong) return;

        setCreatingSong(true);
        router.post(route('projects.songs.store', project.id), {name: songName.trim()}, {
            onFinish: () => setCreatingSong(false),
            onSuccess: () => setSongModalOpen(false),
        });
    };

    const deleteSong = async (song: Props['songs'][number]) => {
        const confirmed = await appConfirm(tMusic('delete_confirm', {name: song.name}), {danger: true});
        if (!confirmed) return;
        router.delete(route('songs.destroy', song.id), {preserveScroll: true});
    };

    useEffect(() => {
        setLocalChapters(chapters);
    }, [chapters]);

    const sensors = useSensors(
        useSensor(PointerSensor, {
            activationConstraint: { distance: 6 }, // permite clicar sem arrastar
        }),
    );

    const handleDragEnd = (event: DragEndEvent) => {
        const { active, over } = event;
        if (!over || active.id === over.id) return;

        const oldIndex = localChapters.findIndex((c) => c.id === active.id);
        const newIndex = localChapters.findIndex((c) => c.id === over.id);
        if (oldIndex === -1 || newIndex === -1) return;

        const reordered = arrayMove(localChapters, oldIndex, newIndex);
        // Atualização otimista local
        setLocalChapters(reordered);

        router.post(
            route('chapters.reorder', project.id),
            { order: reordered.map((c) => c.id) },
            { preserveScroll: true, preserveState: true },
        );
    };

    const openModal = () => {
        clearErrors();
        setData('name', t('projects.show.default_name', {number: chapters.length + 1}));
        setModalOpen(true);
    };

    const closeModal = () => {
        setModalOpen(false);
        reset();
        clearErrors();
    };

    const createChapter = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        void postChapter(route('chapters.store', project.id), {
            onSuccess: closeModal,
        });
    };

    const handleChapterContextMenu = (chapter: Chapter, e: ReactMouseEvent<HTMLElement>) => {
        e.preventDefault();
        setChapterMenu({ x: e.clientX, y: e.clientY, chapter });
    };

    const closeChapterMenu = () => setChapterMenu(null);

    const chapterMenuItems = (): ContextMenuItem[] => {
        if (!chapterMenu) return [];
        const { chapter } = chapterMenu;
        return [
            {
                label: t('projects.show.rename'),
                icon: <Pencil size={15} />,
                onSelect: () => {
                    setRenameValue(chapter.name);
                    setRenaming(chapter);
                },
            },
            {
                label: t('projects.show.remove_dub'),
                icon: <Trash2 size={15} />,
                onSelect: () => setConfirmDelete(chapter),
            },
        ];
    };

    const submitRename = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (!renaming) return;
        router.patch(
            route('chapters.update', [project.id, renaming.id]),
            { name: renameValue },
            {
                preserveScroll: true,
                onSuccess: () => setRenaming(null),
            },
        );
    };

    const deleteChapter = (chapter: Chapter) => {
        router.delete(route('chapters.destroy', [project.id, chapter.id]), {
            preserveScroll: true,
        });
    };

    return (
        <AppLayout
            title={project.name}
            actions={
                <>
                    {/* Vínculo do Google Drive (backup da série; workspaces
                        futuros — docs/tasks/T10–T13) */}
                    <div className="group relative flex items-center">
                        {project.drive_linked ? (
                            <button
                                type="button"
                                onClick={disconnectDrive}
                                className="flex items-center gap-2 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-1.5 text-sm text-emerald-300 transition hover:bg-emerald-500/20"
                            >
                                <CloudUpload size={15} />
                                {t('projects.show.drive_linked')}
                            </button>
                        ) : (
                            <button
                                type="button"
                                onClick={connectDrive}
                                className="flex items-center gap-2 rounded-lg border border-white/10 px-3 py-1.5 text-sm text-gray-200 transition hover:border-sky-400/40 hover:bg-white/5"
                            >
                                <CloudUpload size={15} className="text-sky-400" />
                                {t('projects.show.drive_link')}
                            </button>
                        )}
                        <span className="pointer-events-none absolute right-0 top-full z-50 mt-2 hidden w-72 whitespace-normal rounded-md bg-black px-3 py-2 text-xs font-normal text-white shadow-lg group-hover:block">
                            {t('projects.show.drive_help')}
                        </span>
                    </div>
                    <button
                        type="button"
                        onClick={connectDrive}
                        aria-label={t('projects.show.drive_help')}
                        title={t('projects.show.drive_help')}
                        className="flex h-7 w-7 items-center justify-center rounded-full border border-white/10 text-xs font-semibold text-gray-400 transition hover:border-sky-400/40 hover:text-white"
                    >
                        ?
                    </button>
                </>
            }
        >
            <Head title={project.name} />

            {/* Flash de status (vínculo/desvínculo do Drive) */}
            {status && (
                <div className="mb-4 rounded-lg border border-sky-500/30 bg-sky-500/10 px-4 py-2.5 text-sm text-sky-300">
                    {t(status)}
                </div>
            )}

            <div className="flex flex-row items-start gap-6">
                {/* Col-3: dados do projeto */}
                <div style={{ flex: '0 0 auto', width: 450 }}>
                    <div
                        className="mt-4 overflow-hidden rounded-xl border border-white/10 bg-gray-800"
                        style={{ width: 450, height: 675 }}
                    >
                    {project.cover_url ? (
                        <img
                            src={project.cover_url}
                            alt={project.name}
                            className="h-full w-full object-cover"
                        />
                    ) : (
                        <div className="flex h-full items-center justify-center text-gray-600">
                            <Film size={40} />
                        </div>
                    )}
                </div>

                    {/* Avatares dos locutores usados no projeto */}
                    {voices.length > 0 && (
                        <div className="mt-4 flex flex-wrap items-center gap-2">
                            {voices.map((voice) => (
                                <span
                                    key={voice.id}
                                    title={voice.name}
                                    className="flex h-8 w-8 items-center justify-center overflow-hidden rounded-full bg-gray-800 text-gray-400 ring-1 ring-white/10"
                                >
                                    {voice.avatar_url ? (
                                        <img
                                            src={voice.avatar_url}
                                            alt={voice.name}
                                            className="h-full w-full object-cover"
                                        />
                                    ) : (
                                        <Mic size={14} />
                                    )}
                                </span>
                            ))}
                        </div>
                    )}

                    <p className="mt-4 text-sm text-gray-400">
                        {project.description || t('projects.show.no_description')}
                    </p>
                </div>

                {/* Col-9: capítulos */}
                <div style={{ flex: '1 1 0%', minWidth: 0 }}>
                    <div className="flex items-center justify-between">
                        <h3 className="text-sm font-semibold uppercase tracking-wide text-gray-500">
                            {t('projects.show.dubbings_title')}
                        </h3>
                        <span className="text-xs text-gray-500">
                            {t('projects.show.dub_count', {count: chapters.length})}
                        </span>
                    </div>

                    <div className="mt-4 flex flex-row flex-wrap gap-4">
                <DndContext
                    sensors={sensors}
                    collisionDetection={closestCenter}
                    onDragEnd={handleDragEnd}
                >
                    <SortableContext
                        items={localChapters.map((c) => c.id)}
                        strategy={rectSortingStrategy}
                    >
                        {localChapters.map((chapter) => (
                            <SortableChapterCard
                                key={chapter.id}
                                chapter={chapter}
                                projectId={project.id}
                                onContextMenu={handleChapterContextMenu}
                            />
                        ))}
                    </SortableContext>
                </DndContext>

                {/* Card: Adicionar Nova Dublagem (novo capítulo) */}
                <button
                    type="button"
                    onClick={openModal}
                    style={{ flex: '1 1 calc(33.333% - 11px)', maxWidth: 'calc(33.333% - 11px)' }}
                    disabled={processing}
                    className="flex min-h-24 px-16 flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-white/10 bg-gray-900/50 text-gray-500 transition hover:border-sky-500/50 hover:text-sky-400"
                >
                    <Plus size={20} />
                    <span className="text-xs font-medium">
                        {t('projects.show.new_dub')}
                    </span>
                </button>
                    </div>

                    {/* Canções do projeto (módulo de músicas — S5) */}
                    <div className="mt-8">
                        <div className="flex items-center justify-between">
                            <h3 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-500">
                                <Music size={14} className="text-sky-400"/>
                                {tMusic('title')}
                            </h3>
                            <button
                                type="button"
                                onClick={openSongModal}
                                className="flex items-center gap-1.5 rounded-md border border-white/10 px-3 py-1.5 text-xs text-gray-300 transition hover:border-sky-500/50 hover:text-sky-300"
                            >
                                <Plus size={13}/>
                                {tMusic('new_song')}
                            </button>
                        </div>

                        {songs.length === 0 ? (
                            <p className="mt-3 rounded-lg border border-dashed border-white/10 px-3 py-5 text-center text-xs text-gray-600">
                                {tMusic('index_empty_hint')}
                            </p>
                        ) : (
                            <ul className="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                                {songs.map((song) => (
                                    <li
                                        key={song.id}
                                        className="group relative rounded-xl border border-white/10 bg-gray-900 p-4 transition hover:border-sky-500/50"
                                    >
                                        <button
                                            type="button"
                                            onClick={() => setConfirmDeleteSong(song)}
                                            className="absolute right-2 top-2 rounded-full p-1.5 text-gray-500 opacity-0 transition hover:bg-red-500/10 hover:text-red-300 group-hover:opacity-100"
                                            title={tMusic('delete')}
                                        >
                                            <Trash2 size={13}/>
                                        </button>
                                        <Link
                                            href={route('songs.show', song.id)}
                                            className="flex items-center gap-3"
                                        >
                                            <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-sky-500/10 text-sky-400">
                                                <Music size={20}/>
                                            </span>
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-white">{song.name}</p>
                                                <p className="text-xs text-gray-500">
                                                    {formatDuration(song.duration_seconds ?? 0)}
                                                    {song.extract_status === 'ready' ? ` · ${tMusic('status_extract_ready')}` : ''}
                                                    {song.latest_generation
                                                        ? ` · ${tMusic('status_generation_' + song.latest_generation.status)}`
                                                        : ''}
                                                </p>
                                            </div>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </div>

            {/* Modal: Nova Dublagem */}
            <Modal show={modalOpen} onClose={closeModal} maxWidth="lg" dark>
                <form onSubmit={createChapter} className="p-6">
                    <div className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold text-white">
                            {t('projects.show.new_dub')}
                        </h2>
                        <button
                            type="button"
                            onClick={closeModal}
                            className="text-gray-400 hover:text-white"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    <div className="mt-6">
                        <InputLabel htmlFor="name" value={t('projects.show.dub_title_label')} />
                        <TextInput
                            id="name"
                            type="text"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            className="mt-1 block w-full"
                            required
                            autoFocus
                        />
                        <InputError message={errors.name} className="mt-2" />
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={closeModal}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {t('projects.show.cancel')}
                        </button>
                        <PrimaryButton disabled={processing}>
                            {processing ? t('projects.show.saving') : t('projects.show.save')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>

            {/* Modal: Nova canção (módulo de músicas) */}
            <Modal show={songModalOpen} onClose={() => setSongModalOpen(false)} maxWidth="lg" dark>
                <form onSubmit={createSong} className="p-6">
                    <div className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold text-white">
                            {tMusic('new_song_title')}
                        </h2>
                        <button
                            type="button"
                            onClick={() => setSongModalOpen(false)}
                            className="text-gray-400 hover:text-white"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    <div className="mt-6">
                        <InputLabel htmlFor="song-name" value={tMusic('new_song_name_label')} />
                        <TextInput
                            id="song-name"
                            type="text"
                            value={songName}
                            onChange={(e) => setSongName(e.target.value)}
                            className="mt-1 block w-full"
                            required
                            autoFocus
                        />
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setSongModalOpen(false)}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {tMusic('cancel')}
                        </button>
                        <PrimaryButton disabled={creatingSong}>
                            {creatingSong ? tMusic('save') : tMusic('create')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>

            {/* Modal: Confirmar remoção da canção (módulo de músicas) */}
            {confirmDeleteSong !== null && (
                <Modal
                    show={confirmDeleteSong !== null}
                    onClose={() => setConfirmDeleteSong(null)}
                    maxWidth="md"
                    dark
                >
                    <div className="p-6 text-center">
                        <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-500/15 text-red-400">
                            <Trash2 size={28} />
                        </div>
                        <h3 className="mt-4 text-lg font-bold text-white">
                            {tMusic('delete')}
                        </h3>
                        <p className="mt-2 text-sm text-gray-400">
                            {tMusic('delete_confirm', {name: confirmDeleteSong.name})}
                        </p>
                        <div className="mt-6 flex justify-center gap-3">
                            <button
                                type="button"
                                onClick={() => setConfirmDeleteSong(null)}
                                className="rounded-lg border border-white/10 px-5 py-2 text-sm font-medium text-gray-300 transition hover:bg-white/5"
                            >
                                {tMusic('cancel')}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    void deleteSong(confirmDeleteSong);
                                    setConfirmDeleteSong(null);
                                }}
                                className="rounded-lg bg-red-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-red-500"
                            >
                                {t('projects.show.confirm')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

            {/* Context Menu: Dublagem */}
            {chapterMenu && (
                <ContextMenu
                    x={chapterMenu.x}
                    y={chapterMenu.y}
                    items={chapterMenuItems()}
                    onClose={closeChapterMenu}
                />
            )}

            {/* Modal: Confirmar remoção da dublagem */}
            <Modal
                show={confirmDelete !== null}
                onClose={() => setConfirmDelete(null)}
                maxWidth="md"
                dark
            >
                <div className="p-6 text-center">
                    <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-500/15 text-red-400">
                        <Trash2 size={28} />
                    </div>
                    <h3 className="mt-4 text-lg font-bold text-white">
                        {t('projects.show.remove_confirm_title')}
                    </h3>
                    <p className="mt-2 text-sm text-gray-400">
                        {t('projects.show.delete_body_prefix')}{' '}
                        <span className="font-semibold text-gray-200">{confirmDelete?.name}</span>{' '}
                        {t('projects.show.delete_body_suffix')}
                    </p>
                    <div className="mt-6 flex justify-center gap-3">
                        <button
                            type="button"
                            onClick={() => setConfirmDelete(null)}
                            className="rounded-lg border border-white/10 px-5 py-2 text-sm font-medium text-gray-300 transition hover:bg-white/5"
                        >
                            {t('projects.show.cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                if (confirmDelete) deleteChapter(confirmDelete);
                                setConfirmDelete(null);
                            }}
                            className="rounded-lg bg-red-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-red-500"
                        >
                        {t('projects.show.confirm')}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Modal: Alterar nome da dublagem */}
            <Modal
                show={renaming !== null}
                onClose={() => setRenaming(null)}
                maxWidth="lg"
                dark
            >
                <form onSubmit={submitRename} className="p-6">
                    <div className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold text-white">
                            {t('projects.show.rename_title')}
                        </h2>
                        <button
                            type="button"
                            onClick={() => setRenaming(null)}
                            className="text-gray-400 hover:text-white"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    <div className="mt-6">
                        <InputLabel htmlFor="rename-name" value={t('projects.show.dub_title_label')} />
                        <TextInput
                            id="rename-name"
                            type="text"
                            value={renameValue}
                            onChange={(e) => setRenameValue(e.target.value)}
                            className="mt-1 block w-full"
                            required
                            autoFocus
                        />
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setRenaming(null)}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {t('projects.show.cancel')}
                        </button>
                        <PrimaryButton>
                            {t('projects.show.save')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AppLayout>
    );
}
