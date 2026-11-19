import {Head, router} from '@inertiajs/react';
import {FolderOpen, Loader2, Music, Plus, Star, Trash2} from 'lucide-react';
import {FormEvent, useEffect, useState} from 'react';
import {useTranslation} from 'react-i18next';
import AppLayout from '@/Layouts/AppLayout';
import PrimaryButton from '@/Components/PrimaryButton';
import Modal from '@/Components/Modal';
import {appAlert, appConfirm} from '@/Components/Dialog';

interface SongEntry {
    id: number;
    project_id: number;
    project_name?: string;
    name: string;
    extract_status: string;
    original_duration_seconds: number | null;
    updated_at?: string;
    latest_generation?: {
        status: string;
        engine: string;
        duration_seconds: number | null;
    } | null;
}

interface ProjectEntry {
    id: number;
    name: string;
}

interface Props {
    songs: SongEntry[];
    projects: ProjectEntry[];
}

/**
 * Biblioteca de canções do módulo de dublagem de músicas (covers —
 * docs/MODULO_MUSICAS): lista global com o status da última geração e
 * acesso ao estúdio de cada canção (Pages/Songs/Show).
 */
export default function SongsIndex({songs, projects}: Props) {
    const {t} = useTranslation('translation', {keyPrefix: 'music'});

    const [createOpen, setCreateOpen] = useState(false);
    const [creating, setCreating] = useState(false);
    const [name, setName] = useState('');
    const [projectId, setProjectId] = useState<string>('');
    const [deletingId, setDeletingId] = useState<number | null>(null);
    // Filtro por projeto (S5): "todos" ou um projeto específico
    const [filterProject, setFilterProject] = useState<string>('all');
    const filtered = filterProject === 'all'
        ? songs
        : songs.filter((song) => String(song.project_id) === filterProject);

    useEffect(() => {
        if (createOpen) {
            setName('');
            setProjectId(projects[0]?.id != null ? String(projects[0].id) : '');
        }
    }, [createOpen, projects]);

    const submitCreate = (event: FormEvent) => {
        event.preventDefault();
        if (!projectId || !name.trim() || creating) return;

        setCreating(true);
        router.post(
            route('projects.songs.store', Number(projectId)),
            {name: name.trim()},
            {
                onFinish: () => setCreating(false),
                onError: (errors) => {
                    setCreating(false);
                    void appAlert(errors.name ?? t('create_error'), {danger: true});
                },
            },
        );
    };

    const deleteSong = async (song: SongEntry) => {
        const confirmed = await appConfirm(t('delete_confirm', {name: song.name}), {danger: true});
        if (!confirmed) return;

        setDeletingId(song.id);
        router.delete(route('songs.destroy', song.id), {
            onFinish: () => setDeletingId(null),
        });
    };

    const statusLabel = (song: SongEntry): string => {
        if (song.extract_status === 'processing') return t('status_extract_processing');
        if (song.extract_status === 'ready') return t('status_extract_ready');
        if (song.extract_status === 'failed') return t('status_extract_failed');
        return t('status_no_audio');
    };

    return (
        <AppLayout title={t('title')}>
            <Head title={t('title')}/>

            <div className="mb-6 flex items-start justify-between gap-4">
                <div>
                    <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                        <Music size={20} className="text-sky-400"/>
                        {t('title')}
                    </h2>
                    <p className="mt-1 text-sm text-gray-500">{t('subtitle')}</p>
                </div>
                <PrimaryButton
                    onClick={() => setCreateOpen(true)}
                    disabled={projects.length === 0}
                    title={projects.length === 0 ? t('need_project') : undefined}
                    className="!bg-sky-500 !text-gray-950"
                >
                    <span className="flex items-center gap-2">
                        <Plus size={14}/>
                        {t('new_song')}
                    </span>
                </PrimaryButton>
            </div>

            {projects.length === 0 ? (
                <div className="rounded-2xl border border-dashed border-white/10 bg-gray-900/50 px-6 py-16 text-center">
                    <FolderOpen size={28} className="mx-auto text-gray-600"/>
                    <p className="mt-3 text-sm text-gray-400">{t('need_project')}</p>
                </div>
            ) : songs.length === 0 ? (
                <div className="rounded-2xl border border-dashed border-white/10 bg-gray-900/50 px-6 py-16 text-center">
                    <Music size={28} className="mx-auto text-gray-600"/>
                    <p className="mt-3 text-sm text-gray-400">{t('index_empty_title')}</p>
                    <p className="mx-auto mt-1 max-w-md text-xs leading-snug text-gray-600">{t('index_empty_hint')}</p>
                </div>
            ) : (
                <>
                <div className="mb-4 flex items-center gap-2">
                    <label htmlFor="song-filter" className="text-xs uppercase tracking-wide text-gray-500">
                        {t('project_label')}
                    </label>
                    <select
                        id="song-filter"
                        value={filterProject}
                        onChange={(e) => setFilterProject(e.target.value)}
                        className="rounded-md border border-white/10 bg-gray-900 px-3 py-1.5 text-sm text-gray-200 focus:border-sky-400 focus:outline-none"
                    >
                        <option value="all">{t('filter_all')}</option>
                        {projects.map((project) => (
                            <option key={project.id} value={project.id}>{project.name}</option>
                        ))}
                    </select>
                </div>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {filtered.map((song) => (
                        <div
                            key={song.id}
                            className="group flex flex-col justify-between rounded-xl border border-white/10 bg-gray-900/50 p-4 transition hover:border-sky-400/40"
                        >
                            <div>
                                <button
                                    type="button"
                                    onClick={() => router.get(route('songs.show', song.id))}
                                    className="flex w-full items-start gap-2 text-left"
                                    title={t('open_studio')}
                                >
                                    <Music size={16} className="mt-0.5 shrink-0 text-sky-400"/>
                                    <span className="min-w-0">
                                        <span className="block truncate text-sm font-medium text-gray-100">{song.name}</span>
                                        <span className="mt-0.5 block truncate text-[11px] text-gray-500">
                                            {t('project_label')}: {song.project_name ?? '—'}
                                        </span>
                                    </span>
                                </button>
                                <div className="mt-3 flex flex-wrap items-center gap-2 text-[10px]">
                                    <span className="rounded-full border border-white/10 bg-gray-900/60 px-2 py-0.5 text-gray-400">
                                        {statusLabel(song)}
                                    </span>
                                    {song.latest_generation && (
                                        <span className="flex items-center gap-1 rounded-full border border-sky-500/30 bg-sky-500/10 px-2 py-0.5 text-sky-300">
                                            <Star size={9}/>
                                            {t('latest_generation')}:{' '}
                                            {song.latest_generation.status === 'ready'
                                                ? t('status_generation_ready')
                                                : song.latest_generation.status === 'failed'
                                                    ? t('status_generation_failed')
                                                    : t('status_generation_processing')}
                                        </span>
                                    )}
                                </div>
                            </div>
                            <div className="mt-4 flex items-center justify-between">
                                <button
                                    type="button"
                                    onClick={() => router.get(route('songs.show', song.id))}
                                    className="rounded-md border border-white/10 px-2.5 py-1.5 text-[11px] text-gray-300 transition hover:border-sky-400/50 hover:text-white"
                                >
                                    {t('open_studio')}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => void deleteSong(song)}
                                    disabled={deletingId === song.id}
                                    className="rounded-full p-2 text-gray-500 transition hover:bg-red-500/10 hover:text-red-300 disabled:opacity-40"
                                    title={t('delete')}
                                >
                                    {deletingId === song.id ? <Loader2 size={14} className="animate-spin"/> : <Trash2 size={14}/>}
                                </button>
                            </div>
                        </div>
                    ))}
                </div>
                </>
            )}

            <Modal show={createOpen} onClose={() => setCreateOpen(false)} maxWidth="sm" dark style={{width: '26rem'}}>
                <form onSubmit={submitCreate} className="p-6">
                    <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                        <Music size={20} className="text-sky-400"/>
                        <h2 className="text-lg font-semibold text-white">{t('new_song_title')}</h2>
                    </div>

                    <div className="mt-4 space-y-4">
                        <div>
                            <label htmlFor="song-project" className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('new_song_project_label')}
                            </label>
                            <select
                                id="song-project"
                                value={projectId}
                                onChange={(e) => setProjectId(e.target.value)}
                                required
                                className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                            >
                                {projects.map((project) => (
                                    <option key={project.id} value={project.id}>{project.name}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="song-name" className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('new_song_name_label')}
                            </label>
                            <input
                                id="song-name"
                                type="text"
                                value={name}
                                onChange={(e) => setName(e.target.value)}
                                required
                                maxLength={255}
                                autoFocus
                                className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                            />
                        </div>
                    </div>

                    <div className="mt-6 flex justify-end gap-3 border-t border-white/10 pt-4">
                        <button
                            type="button"
                            onClick={() => setCreateOpen(false)}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                        >
                            {t('cancel')}
                        </button>
                        <PrimaryButton type="submit" disabled={creating || !name.trim()} className="!bg-sky-500 !text-gray-950">
                            <span className="flex items-center gap-2">
                                {creating && <Loader2 size={14} className="animate-spin"/>}
                                {t('create')}
                            </span>
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AppLayout>
    );
}
