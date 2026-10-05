import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import Modal from '@/Components/Modal';
import GuestLayout from '@/Layouts/GuestLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { Loader2, Plus } from 'lucide-react';
import axios from 'axios';
import { useEffect, useState } from 'react';

const selectClasses =
    'mt-1 block w-full rounded-md rounded-r-none border-gray-700 bg-gray-900 text-white shadow-sm focus:border-sky-500 focus:ring-sky-500';

export default function Register({ workGroups = [] }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
        work_group_id: '',
    });

    // Grupos em estado local para o grupo recém-criado já aparecer no select
    // sem recarregar a página; sincroniza quando as props chegam atualizadas
    // (ex.: re-render por erro de validação do registro).
    const [groups, setGroups] = useState(workGroups);
    useEffect(() => setGroups(workGroups ?? []), [workGroups]);

    // Modal "Adicionar grupo de trabalho"
    const [createOpen, setCreateOpen] = useState(false);
    const [groupName, setGroupName] = useState('');
    const [groupSaving, setGroupSaving] = useState(false);
    const [groupError, setGroupError] = useState(null);

    const submit = (e) => {
        e.preventDefault();

        post(route('register'), {
            onFinish: () => reset('password', 'password_confirmation'),
        });
    };

    const createGroup = async (e) => {
        e.preventDefault();
        if (groupSaving) return;

        setGroupSaving(true);
        setGroupError(null);

        try {
            const { data: payload } = await axios.post(
                route('work-groups.store'),
                { name: groupName.trim() },
            );

            if (payload.ok) {
                setGroups((current) => [...current, payload.group]);
                setData('work_group_id', String(payload.group.id));
                setCreateOpen(false);
                setGroupName('');
            } else {
                setGroupError(payload.message ?? 'Could not create the group.');
            }
        } catch (requestError) {
            const response = requestError?.response?.data;
            setGroupError(
                response?.errors?.name?.[0] ??
                    response?.message ??
                    'Could not create the group.',
            );
        } finally {
            setGroupSaving(false);
        }
    };

    return (
        <GuestLayout>
            <Head title="Register" />

            <form onSubmit={submit}>
                <div>
                    <InputLabel htmlFor="name" value="Name" />

                    <TextInput
                        id="name"
                        name="name"
                        value={data.name}
                        className="mt-1 block w-full"
                        autoComplete="name"
                        isFocused={true}
                        onChange={(e) => setData('name', e.target.value)}
                        required
                    />

                    <InputError message={errors.name} className="mt-2" />
                </div>

                <div className="mt-4">
                    <InputLabel htmlFor="email" value="Email" />

                    <TextInput
                        id="email"
                        type="email"
                        name="email"
                        value={data.email}
                        className="mt-1 block w-full"
                        autoComplete="username"
                        onChange={(e) => setData('email', e.target.value)}
                        required
                    />

                    <InputError message={errors.email} className="mt-2" />
                </div>

                {/* Grupo de trabalho: obrigatório; criável na hora pelo modal
                    ao lado do select (botão colado na borda direita). */}
                <div className="mt-4">
                    <InputLabel htmlFor="work_group_id" value="Work group" />

                    <div className="mt-1 flex">
                        <select
                            id="work_group_id"
                            name="work_group_id"
                            value={data.work_group_id}
                            onChange={(e) =>
                                setData('work_group_id', e.target.value)
                            }
                            required
                            className={selectClasses}
                        >
                            <option value="">Select a work group</option>
                            {groups.map((group) => (
                                <option key={group.id} value={group.id}>
                                    {group.name}
                                </option>
                            ))}
                        </select>
                        <button
                            type="button"
                            onClick={() => {
                                setGroupError(null);
                                setGroupName('');
                                setCreateOpen(true);
                            }}
                            title="Add a work group"
                            className="inline-flex items-center gap-1.5 rounded-md rounded-l-none border border-l-0 border-gray-700 bg-sky-500 px-3 text-sm font-semibold text-gray-950 transition hover:bg-sky-400"
                        >
                            <Plus size={14} />
                            Add
                        </button>
                    </div>

                    <InputError
                        message={errors.work_group_id}
                        className="mt-2"
                    />
                </div>

                <div className="mt-4">
                    <InputLabel htmlFor="password" value="Password" />

                    <TextInput
                        id="password"
                        type="password"
                        name="password"
                        value={data.password}
                        className="mt-1 block w-full"
                        autoComplete="new-password"
                        onChange={(e) => setData('password', e.target.value)}
                        required
                    />

                    <InputError message={errors.password} className="mt-2" />
                </div>

                <div className="mt-4">
                    <InputLabel
                        htmlFor="password_confirmation"
                        value="Confirm Password"
                    />

                    <TextInput
                        id="password_confirmation"
                        type="password"
                        name="password_confirmation"
                        value={data.password_confirmation}
                        className="mt-1 block w-full"
                        autoComplete="new-password"
                        onChange={(e) =>
                            setData('password_confirmation', e.target.value)
                        }
                        required
                    />

                    <InputError
                        message={errors.password_confirmation}
                        className="mt-2"
                    />
                </div>

                <div className="mt-4 flex items-center justify-end">
                    <Link
                        href={route('login')}
                        className="rounded-md text-sm text-gray-400 underline hover:text-white focus:outline-none focus:ring-2 focus:ring-sky-500 focus:ring-offset-2 focus:ring-offset-gray-900"
                    >
                        Already registered?
                    </Link>

                    <PrimaryButton className="ms-4" disabled={processing}>
                        Register
                    </PrimaryButton>
                </div>
            </form>

            {/* Criação de grupo de trabalho: nasce vinculado ao select acima */}
            <Modal
                show={createOpen}
                onClose={() => setCreateOpen(false)}
                maxWidth="md"
                dark
            >
                <form onSubmit={createGroup} className="p-6">
                    <h2 className="text-base font-semibold text-white">
                        New work group
                    </h2>
                    <p className="mt-1 text-xs text-gray-500">
                        The user being registered will be linked to this group.
                    </p>

                    <div className="mt-4">
                        <InputLabel htmlFor="work_group_name" value="Name" />

                        <TextInput
                            id="work_group_name"
                            name="name"
                            value={groupName}
                            isFocused={true}
                            onChange={(e) => setGroupName(e.target.value)}
                            maxLength={255}
                            required
                        />

                        {groupError && (
                            <p className="mt-2 text-xs text-red-400">
                                {groupError}
                            </p>
                        )}
                    </div>

                    <div className="mt-4 flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={() => setCreateOpen(false)}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            disabled={groupSaving}
                            className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {groupSaving && (
                                <Loader2 size={14} className="animate-spin" />
                            )}
                            Create
                        </button>
                    </div>
                </form>
            </Modal>
        </GuestLayout>
    );
}
