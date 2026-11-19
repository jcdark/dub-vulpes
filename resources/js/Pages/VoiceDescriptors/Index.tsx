import AppLayout from '@/Layouts/AppLayout';
import { appConfirm } from '@/Components/Dialog';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { AudioLines, Plus, Trash2, X } from 'lucide-react';
import { FormEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { localeField } from '@/i18n';
import TagsSwitcher from '@/Components/TagsSwitcher';

interface VoiceDescriptor {
    id: number;
    name_pt: string;
    name_en: string;
    name_es: string;
    name_fr: string;
    name_ch: string;
}

type DescriptorForm = {
    name_pt: string;
    name_en: string;
    name_es: string;
    name_fr: string;
    name_ch: string;
};

interface Props {
    descriptors: VoiceDescriptor[];
}

const emptyForm: DescriptorForm = {
    name_pt: '',
    name_en: '',
    name_es: '',
    name_fr: '',
    name_ch: '',
};

export default function VoiceDescriptorsIndex({ descriptors }: Props) {
    const { t, i18n } = useTranslation();
    const status = usePage().props.status as string | undefined;
    const [modalOpen, setModalOpen] = useState(false);
    const {
        data,
        setData,
        post,
        processing,
        errors,
        reset,
        clearErrors,
    } = useForm<DescriptorForm>({ ...emptyForm });

    const openModal = () => {
        clearErrors();
        setModalOpen(true);
    };

    const closeModal = () => {
        setModalOpen(false);
        reset({ ...emptyForm });
        clearErrors();
    };

    const submit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        void post(route('voiceDescriptors.store'), {
            onSuccess: closeModal,
        });
    };

    const remove = async (descriptor: VoiceDescriptor) => {
        const confirmed = await appConfirm(t('voice_descriptors.remove_confirm', {name: localeField(descriptor, 'name', i18n.language)}), {danger: true, confirmLabel: t('voice_descriptors.remove_button')});
        if (!confirmed) return;
        router.delete(route('voiceDescriptors.destroy', descriptor.id), {
            preserveScroll: true,
        });
    };

    return (
        <AppLayout title={t('voice_descriptors.title')}>
            <Head title={t('voice_descriptors.title')} />

            {status && (
                <div className="mb-4 rounded-lg border border-sky-500/30 bg-sky-500/10 px-4 py-2.5 text-sm text-sky-300">
                    {status}
                </div>
            )}

            <div className="mb-6 flex items-center justify-between">
                <div>
                    <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                        <AudioLines size={20} className="text-sky-400" />
                        {t('voice_descriptors.title')}
                    </h2>
                    <p className="mt-1 text-sm text-gray-500">
                        {t('voice_descriptors.count_prefix', {count: descriptors.length})}{' '}
                        {t('voice_descriptors.count_suffix')}
                    </p>
                </div>
                <div className="flex items-center gap-3">
                    <TagsSwitcher />
                    <PrimaryButton onClick={openModal}>
                        <Plus size={16} className="mr-2" />
                        {t('voice_descriptors.register')}
                    </PrimaryButton>
                </div>
            </div>

            {descriptors.length === 0 ? (
                <div className="flex flex-col items-center gap-2 rounded-xl border border-dashed border-white/10 bg-gray-900/50 py-16 text-center text-sm text-gray-500">
                    <AudioLines size={36} className="text-gray-700" />
                    {t('voice_descriptors.empty')}
                </div>
            ) : (
                <ul
                    id="voice-descriptors-list"
                    className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
                >
                    {descriptors.map((descriptor) => (
                        <li
                            key={descriptor.id}
                            id={`voice-descriptor-${descriptor.id}`}
                            className="group flex items-center justify-between gap-3 rounded-xl border border-transparent bg-gray-900/50 px-4 py-3 transition-colors hover:border-white/10 hover:bg-white/5"
                        >
                            <div className="min-w-0">
                                <p className="truncate text-sm font-medium text-white">
                                    {localeField(descriptor, 'name', i18n.language)}
                                </p>
                                <p className="truncate text-xs text-gray-500">
                                    [{descriptor.name_en}]
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => remove(descriptor)}
                                className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-gray-500 transition hover:bg-red-500/10 hover:text-red-400 focus:outline-none"
                                title={t('voice_descriptors.remove_title')}
                            >
                                <Trash2 size={14} />
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            {/* Modal: Cadastrar Descrição de Voz */}
            <Modal show={modalOpen} onClose={closeModal} maxWidth="md" dark>
                <form onSubmit={submit} className="p-6">
                    <div className="flex items-center justify-between border-b border-white/10 pb-4">
                        <h2 className="text-lg font-semibold text-white">
                            {t('voice_descriptors.register')}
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
                            <InputLabel
                                htmlFor="descriptor-pt"
                                value={t('voice_descriptors.name_pt_label')}
                            />
                            <TextInput
                                id="descriptor-pt"
                                type="text"
                                value={data.name_pt}
                                onChange={(e) =>
                                    setData('name_pt', e.target.value)
                                }
                                className="mt-1 block w-full"
                                placeholder={t('voice_descriptors.name_pt_placeholder')}
                                required
                                autoFocus
                            />
                            <InputError
                                message={errors.name_pt}
                                className="mt-2"
                            />
                        </div>

                        <div>
                            <InputLabel
                                htmlFor="descriptor-en"
                                value={t('voice_descriptors.name_en_label')}
                            />
                            <TextInput
                                id="descriptor-en"
                                type="text"
                                value={data.name_en}
                                onChange={(e) =>
                                    setData('name_en', e.target.value)
                                }
                                className="mt-1 block w-full"
                                placeholder={t('voice_descriptors.name_en_placeholder')}
                                required
                            />
                            <InputError
                                message={errors.name_en}
                                className="mt-2"
                            />
                        </div>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <InputLabel
                                    htmlFor="descriptor-es"
                                    value={t('voice_descriptors.name_es_label')}
                                />
                                <TextInput
                                    id="descriptor-es"
                                    type="text"
                                    value={data.name_es}
                                    onChange={(e) =>
                                        setData('name_es', e.target.value)
                                    }
                                    className="mt-1 block w-full"
                                    placeholder={t('voice_descriptors.name_es_placeholder')}
                                />
                                <InputError
                                    message={errors.name_es}
                                    className="mt-2"
                                />
                            </div>

                            <div>
                                <InputLabel
                                    htmlFor="descriptor-fr"
                                    value={t('voice_descriptors.name_fr_label')}
                                />
                                <TextInput
                                    id="descriptor-fr"
                                    type="text"
                                    value={data.name_fr}
                                    onChange={(e) =>
                                        setData('name_fr', e.target.value)
                                    }
                                    className="mt-1 block w-full"
                                    placeholder={t('voice_descriptors.name_fr_placeholder')}
                                />
                                <InputError
                                    message={errors.name_fr}
                                    className="mt-2"
                                />
                            </div>

                            <div>
                                <InputLabel
                                    htmlFor="descriptor-ch"
                                    value={t('voice_descriptors.name_ch_label')}
                                />
                                <TextInput
                                    id="descriptor-ch"
                                    type="text"
                                    value={data.name_ch}
                                    onChange={(e) =>
                                        setData('name_ch', e.target.value)
                                    }
                                    className="mt-1 block w-full"
                                    placeholder={t('voice_descriptors.name_ch_placeholder')}
                                />
                                <InputError
                                    message={errors.name_ch}
                                    className="mt-2"
                                />
                            </div>
                        </div>
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={closeModal}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 hover:text-white"
                        >
                            {t('voice_descriptors.cancel')}
                        </button>
                        <PrimaryButton disabled={processing}>
                            {processing ? t('voice_descriptors.saving') : t('voice_descriptors.save')}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AppLayout>
    );
}
