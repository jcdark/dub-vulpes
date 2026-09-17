import AppLayout from '@/Layouts/AppLayout';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import ProjectCard, { ProjectCardProject } from '@/Components/ProjectCard';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Head, router, useForm } from '@inertiajs/react';
import { Plus, Search, Trash2, X } from 'lucide-react';
import {
    ChangeEvent,
    FormEvent,
    useMemo,
    useState,
} from 'react';
import { useTranslation } from 'react-i18next';

interface Props {
    projects: (ProjectCardProject & {
        tags: { id: number; name: string }[];
    })[];
}

export default function ProjectsIndex({ projects }: Props) {
    const { t } = useTranslation();
    const {
        data,
        setData,
        post,
        processing,
        errors,
        reset,
        clearErrors,
    } = useForm<{
        name: string;
        description: string;
        cover: File | null;
    }>({
        name: '',
        description: '',
        cover: null,
    });

    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState<ProjectCardProject | null>(null);
    const [confirmDelete, setConfirmDelete] = useState<ProjectCardProject | null>(null);
    const [search, setSearch] = useState('');

    const filteredProjects = useMemo(() => {
        const query = search.trim().toLowerCase();
        if (!query) return projects;
        return projects.filter((p) => p.name.toLowerCase().includes(query));
    }, [projects, search]);

    const openModal = () => {
        clearErrors();
        setModalOpen(true);
    };

    const closeModal = () => {
        setModalOpen(false);
        reset();
        clearErrors();
    };

    const submit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();

        void post(route('projects.store'), {
            forceFormData: true,
            onSuccess: () => closeModal(),
        });
    };

    const openEditModal = (project: ProjectCardProject) => {
        clearErrors();
        setData('name', project.name);
        setData('description', project.description ?? '');
        setData('cover', null);
        setEditing(project);
    };

    const closeEditModal = () => {
        setEditing(null);
        reset();
        clearErrors();
    };

    const submitEdit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (!editing) return;

        router.post(
            route('projects.update', editing.id),
            {
                name: data.name,
                description: data.description,
                cover: data.cover ?? undefined,
                _method: 'PATCH',
            },
            {
                forceFormData: true,
                onSuccess: () => {
                    setEditing(null);
                    reset();
                    clearErrors();
                },
            },
        );
    };

    return (
        <AppLayout title={t('projects.index.title')}>
            <Head title={t('projects.index.title')} />

            {/* Filtro de pesquisa por nome */}
            <div id="projects-search" className="mb-6 flex max-w-xl items-center gap-2">
                <div className="relative flex-1">
                    <Search
                        size={16}
                        className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"
                    />
                    <input
                        id="projects-search-input"
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('projects.index.search_placeholder')}
                        autoComplete="off"
                        className="block w-full rounded-md border-gray-700 bg-gray-900 py-2 pl-9 pr-3 text-sm text-white shadow-sm placeholder:text-gray-500 focus:border-sky-500 focus:ring-sky-500"
                    />
                </div>
                {search && (
                    <button
                        type="button"
                        id="projects-search-clear"
                        onClick={() => setSearch('')}
                        className="flex shrink-0 items-center rounded-md border border-gray-700 bg-gray-900 p-2 text-gray-500 transition hover:text-white"
                        title={t('projects.index.clear_search')}
                    >
                        <X size={14}/>
                    </button>
                )}
            </div>

            <div className="flex flex-row flex-wrap gap-4">
                {filteredProjects.map((project) => (
                    <ProjectCard
                        key={project.id}
                        project={project}
                        onEdit={openEditModal}
                        onDelete={setConfirmDelete}
                    />
                ))}

                {/* Card: Adicionar Novo Projeto */}
                <button
                    onClick={openModal}
                    className="flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-white/10 bg-gray-900/50 text-gray-500 transition hover:border-sky-500/50 hover:text-sky-400"
                    style={{ height: 230, flex: '1 1 calc(25% - 12px)', maxWidth: 'calc(25% - 12px)' }}
                >
                    <span className="flex h-9 w-9 items-center justify-center rounded-full border border-current bg-gray-500 px-3">
                        <Plus size={18} />
                    </span>
                    <span className="text-xs font-medium">
                        {t('projects.index.add_new')}
                    </span>
                </button>

                {search.trim() !== '' && filteredProjects.length === 0 && (
                    <p
                        id="projects-search-empty"
                        className="col-span-full w-full py-16 text-center text-sm text-gray-500"
                    >
                        {t('projects.index.no_results', {search})}
                    </p>
                )}
            </div>

            {/* Modal: Novo Projeto */}
            <Modal show={modalOpen} onClose={closeModal} maxWidth="lg" dark>
                <form onSubmit={submit} className="p-6" encType="multipart/form-data">
                    <div className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold text-white">
                            {t('projects.index.new_title')}
                        </h2>
                        <button
                            type="button"
                            onClick={closeModal}
                            className="text-gray-400 hover:text-white"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    <div className="mt-6 space-y-5">
                        <div>
                            <InputLabel htmlFor="name" value={t('projects.index.field_title')} />
                            <TextInput
                                id="name"
                                type="text"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                className="mt-1 block w-full"
                                required
                            />
                            <InputError message={errors.name} className="mt-2" />
                        </div>

                        <div>
                            <InputLabel
                                htmlFor="description"
                                value={t('projects.index.field_description')}
                            />
                            <textarea
                                id="description"
                                value={data.description}
                                onChange={(e: ChangeEvent<HTMLTextAreaElement>) =>
                                    setData('description', e.target.value)
                                }
                                rows={4}
                                className="mt-1 block w-full rounded-md border-gray-700 bg-gray-900 text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                            />
                            <InputError
                                message={errors.description}
                                className="mt-2"
                            />
                        </div>

                        <div>
                            <InputLabel htmlFor="cover" value={t('projects.index.field_cover')} />
                            <input
                                id="cover"
                                type="file"
                                accept="image/*"
                                onChange={(e: ChangeEvent<HTMLInputElement>) =>
                                    setData(
                                        'cover',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                                className="mt-1 block w-full text-sm text-gray-400 file:mr-4 file:rounded-md file:border-0 file:bg-sky-500/20 file:px-4 file:py-2 file:text-sm file:font-medium file:text-sky-400 hover:file:bg-sky-500/30"
                            />
                            <InputError
                                message={errors.cover}
                                className="mt-2"
                            />
                        </div>
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={closeModal}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {t('projects.index.cancel')}
                        </button>
                        <PrimaryButton disabled={processing}>
                            {processing ? t('projects.index.saving') : t('projects.index.save')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>

            {/* Modal: Editar Projeto */}
            <Modal show={editing !== null} onClose={closeEditModal} maxWidth="lg" dark>
                <form onSubmit={submitEdit} className="p-6" encType="multipart/form-data">
                    <div className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold text-white">
                            {t('projects.index.edit_title')}
                        </h2>
                        <button
                            type="button"
                            onClick={closeEditModal}
                            className="text-gray-400 hover:text-white"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    <div className="mt-6 space-y-5">
                        <div>
                            <InputLabel htmlFor="edit-name" value={t('projects.index.field_title')} />
                            <TextInput
                                id="edit-name"
                                type="text"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                className="mt-1 block w-full"
                                required
                                autoFocus
                            />
                            <InputError message={errors.name} className="mt-2" />
                        </div>

                        <div>
                            <InputLabel
                                htmlFor="edit-description"
                                value={t('projects.index.field_description')}
                            />
                            <textarea
                                id="edit-description"
                                value={data.description}
                                onChange={(e: ChangeEvent<HTMLTextAreaElement>) =>
                                    setData('description', e.target.value)
                                }
                                rows={4}
                                className="mt-1 block w-full rounded-md border-gray-700 bg-gray-900 text-white shadow-sm focus:border-sky-500 focus:ring-sky-500"
                            />
                            <InputError
                                message={errors.description}
                                className="mt-2"
                            />
                        </div>

                        <div>
                            <InputLabel htmlFor="edit-cover" value={t('projects.index.field_cover')} />
                            <input
                                id="edit-cover"
                                type="file"
                                accept="image/*"
                                onChange={(e: ChangeEvent<HTMLInputElement>) =>
                                    setData(
                                        'cover',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                                className="mt-1 block w-full text-sm text-gray-400 file:mr-4 file:rounded-md file:border-0 file:bg-sky-500/20 file:px-4 file:py-2 file:text-sm file:font-medium file:text-sky-400 hover:file:bg-sky-500/30"
                            />
                            <InputError
                                message={errors.cover}
                                className="mt-2"
                            />
                        </div>
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={closeEditModal}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {t('projects.index.cancel')}
                        </button>
                        <PrimaryButton disabled={processing}>
                            {processing ? t('projects.index.saving') : t('projects.index.save')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>

            {/* Modal: Confirmar remoção do projeto */}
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
                        {t('projects.index.delete_title')}
                    </h3>
                    <p className="mt-2 text-sm text-gray-400">
                        {t('projects.index.delete_body_prefix')}{' '}
                        <span className="font-semibold text-gray-200">{confirmDelete?.name}</span>{' '}
                        {t('projects.index.delete_body_suffix')}
                        <span className="mt-2 block font-semibold text-red-400">
                            {t('projects.index.delete_warning')}
                        </span>
                    </p>
                    <div className="mt-6 flex justify-center gap-3">
                        <button
                            type="button"
                            onClick={() => setConfirmDelete(null)}
                            className="rounded-lg border border-white/10 px-5 py-2 text-sm font-medium text-gray-300 transition hover:bg-white/5"
                        >
                            {t('projects.index.cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                if (confirmDelete) {
                                    router.delete(
                                        route('projects.destroy', confirmDelete.id),
                                    );
                                }
                                setConfirmDelete(null);
                            }}
                            className="rounded-lg bg-red-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-red-500"
                        >
                        {t('projects.index.confirm')}
                        </button>
                    </div>
                </div>
            </Modal>
        </AppLayout>
    );
}
