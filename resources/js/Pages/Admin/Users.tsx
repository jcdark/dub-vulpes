import AppLayout from '@/Layouts/AppLayout';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Head, useForm, usePage } from '@inertiajs/react';
import { Pencil, ShieldCheck, UserPlus, Users as UsersIcon, X } from 'lucide-react';
import { FormEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface ManagedUser {
    id: number;
    name: string;
    email: string;
    profile: string | null;
    email_verified: boolean;
    created_at: string | null;
}

interface Props {
    users: ManagedUser[];
    profiles: string[];
}

type FormData = {
    name: string;
    email: string;
    password: string;
    profile: string;
};

const emptyForm: FormData = { name: '', email: '', password: '', profile: '' };

export default function AdminUsers({ users, profiles }: Props) {
    const { t } = useTranslation();
    const { isDesktop } = usePage().props as { isDesktop: boolean };
    const status = usePage().props.status as string | undefined;
    const [modal, setModal] = useState<{ mode: 'create' } | { mode: 'edit'; user: ManagedUser } | null>(null);

    const { data, setData, post, patch, processing, errors, reset, clearErrors } = useForm<FormData>(emptyForm);

    const openCreate = () => {
        clearErrors();
        reset(emptyForm);
        setModal({ mode: 'create' });
    };

    const openEdit = (user: ManagedUser) => {
        clearErrors();
        reset(emptyForm);
        setData({
            name: user.name,
            email: user.email,
            password: '',
            profile: user.profile ?? '',
        });
        setModal({ mode: 'edit', user });
    };

    const closeModal = () => {
        setModal(null);
        reset(emptyForm);
        clearErrors();
    };

    const submit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();

        if (modal?.mode === 'create') {
            void post(route('admin.users.store'), { onSuccess: closeModal });
        } else if (modal?.mode === 'edit') {
            void patch(route('admin.users.update', { user: modal.user.id }), { onSuccess: closeModal });
        }
    };

    return (
        <AppLayout title={t('admin_users.title')}>
            <Head title={t('admin_users.title')} />

            <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                        <ShieldCheck size={20} className="text-sky-400" />
                        {t('admin_users.title')}
                    </h2>
                    <p className="mt-1 text-sm text-gray-500">
                        {t('admin_users.count', { count: users.length })}
                    </p>
                </div>
                {/* Desktop: usuário único gerenciado na própria instalação —
                    sem cadastro de novos usuários pela UI */}
                {!isDesktop && (
                    <PrimaryButton onClick={openCreate}>
                        <UserPlus size={16} className="mr-2" />
                        {t('admin_users.create')}
                    </PrimaryButton>
                )}
            </div>

            {status && (
                <div className="mb-4 rounded-lg border border-sky-500/30 bg-sky-500/10 px-4 py-2 text-sm text-sky-300">
                    {t(`admin_users.status_${status}`)}
                </div>
            )}

            {users.length === 0 ? (
                <div className="flex flex-col items-center gap-2 rounded-xl border border-dashed border-white/10 bg-gray-900/50 py-16 text-center text-sm text-gray-500">
                    <UsersIcon size={36} className="text-gray-700" />
                    {t('admin_users.empty')}
                </div>
            ) : (
                <div className="overflow-x-auto rounded-xl border border-white/10 bg-gray-900/50">
                    <table className="w-full min-w-[640px] text-left text-sm">
                        <thead>
                            <tr className="border-b border-white/10 text-xs uppercase tracking-wide text-gray-500">
                                <th className="px-4 py-3">{t('admin_users.col_name')}</th>
                                <th className="px-4 py-3">{t('admin_users.col_email')}</th>
                                <th className="px-4 py-3">{t('admin_users.col_profile')}</th>
                                <th className="px-4 py-3">{t('admin_users.col_created')}</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody data-testid="admin-users-rows">
                            {users.map((user) => (
                                <tr
                                    key={user.id}
                                    className="border-b border-white/5 last:border-0 hover:bg-white/5"
                                >
                                    <td className="px-4 py-3 font-medium text-white">
                                        <div className="flex items-center gap-2">
                                            {user.name}
                                            {! user.email_verified && (
                                                <span
                                                                    className="rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] font-semibold text-amber-400"
                                                                    title={t('admin_users.unverified')}
                                                                >
                                                    ?
                                                </span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3 text-gray-400">{user.email}</td>
                                    <td className="px-4 py-3">
                                        {user.profile ? (
                                            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${
                                                user.profile === 'Admin'
                                                    ? 'bg-sky-500/15 text-sky-400'
                                                    : 'bg-gray-500/15 text-gray-300'
                                            }`}>
                                                {user.profile}
                                            </span>
                                        ) : (
                                            <span className="text-xs text-gray-600">—</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-gray-500">
                                        {user.created_at?.slice(0, 10).split('-').reverse().join('/')}
                                    </td>
                                    <td className="px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            onClick={() => openEdit(user)}
                                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-white/10 px-3 text-xs font-medium text-gray-300 transition hover:border-white/25 hover:text-white"
                                        >
                                            <Pencil size={12} />
                                            {t('admin_users.edit')}
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {/* Modal: cadastrar / editar usuário */}
            <Modal show={modal !== null} onClose={closeModal} maxWidth="md" dark>
                <form onSubmit={submit} className="p-6">
                    <div className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold text-white">
                            {modal?.mode === 'edit' ? t('admin_users.edit_title') : t('admin_users.create_title')}
                        </h2>
                        <button
                            type="button"
                            onClick={closeModal}
                            className="text-gray-400 hover:text-white"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    <div className="mt-6 space-y-4">
                        <div>
                            <InputLabel htmlFor="user-name" value={t('admin_users.col_name')} />
                            <TextInput
                                id="user-name"
                                type="text"
                                name="name"
                                value={data.name}
                                className="mt-1 block w-full"
                                autoComplete="name"
                                onChange={(e) => setData('name', e.target.value)}
                                required
                            />
                            <InputError message={errors.name} className="mt-2" />
                        </div>

                        <div>
                            <InputLabel htmlFor="user-email" value={t('admin_users.col_email')} />
                            <TextInput
                                id="user-email"
                                type="email"
                                name="email"
                                value={data.email}
                                className="mt-1 block w-full"
                                autoComplete="email"
                                onChange={(e) => setData('email', e.target.value)}
                                required
                            />
                            <InputError message={errors.email} className="mt-2" />
                        </div>

                        <div>
                            <InputLabel
                                htmlFor="user-password"
                                value={
                                    modal?.mode === 'edit'
                                        ? t('admin_users.password_optional')
                                        : t('admin_users.password')
                                }
                            />
                            <TextInput
                                id="user-password"
                                type="password"
                                name="password"
                                value={data.password}
                                className="mt-1 block w-full"
                                autoComplete="new-password"
                                onChange={(e) => setData('password', e.target.value)}
                                required={modal?.mode === 'create'}
                            />
                            <InputError message={errors.password} className="mt-2" />
                        </div>

                        {/* Desktop: perfil fixo do usuário local — sem troca */}
                        {!isDesktop && (
                            <div>
                                <InputLabel htmlFor="user-profile" value={t('admin_users.col_profile')} />
                                <select
                                    id="user-profile"
                                    name="profile"
                                    value={data.profile}
                                    onChange={(e) => setData('profile', e.target.value)}
                                    className="mt-1 block w-full rounded-lg border-white/10 bg-gray-800 text-white focus:border-sky-500 focus:ring-sky-500"
                                >
                                    <option value="">—</option>
                                    {profiles.map((profile) => (
                                        <option key={profile} value={profile}>
                                            {profile}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.profile} className="mt-2" />
                            </div>
                        )}
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={closeModal}
                            className="rounded-lg px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                        >
                            {t('admin_users.cancel')}
                        </button>
                        <PrimaryButton disabled={processing}>
                            {modal?.mode === 'edit' ? t('admin_users.save') : t('admin_users.create')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AppLayout>
    );
}
