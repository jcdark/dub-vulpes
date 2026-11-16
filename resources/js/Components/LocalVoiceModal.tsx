import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import InputError from '@/Components/InputError';
import LanguageSelect from '@/Components/LanguageSelect';
import VoiceRecorderButton from '@/Components/VoiceRecorderButton';
import {Image as ImageIcon, Mic, Upload} from 'lucide-react';
import {FormEvent, useEffect, useRef, useState} from 'react';
import {router, useForm, usePage} from '@inertiajs/react';
import {useTranslation} from 'react-i18next';
import {appAlert} from '@/Components/Dialog';

interface LocalVoiceModalProps {
    open: boolean;
    onClose: () => void;
    /** Engines TTS locais (config/engines.php) para o select de motor. */
    localEngines?: {id: string; label: string}[];
    /** Áudio pré-anexado (candidata do voice design) — esconde o upload. */
    initialAudio?: File | null;
    /** Texto da prévia que gerou a candidata — entra como "Texto do clipe". */
    initialExampleText?: string | null;
    /** Callback de sucesso (fluxo usado dentro do CreateVoiceModal). */
    onCreated?: () => void;
}

/**
 * Criação de voz local canônica: upload de clipe de referência (10–30 s)
 * + texto de exemplo + motor local preferido — com os mesmos campos do
 * modelo Fish Audio: idioma (bandeira PT-BR/PT-PT etc.), tags e avatar.
 */
export default function LocalVoiceModal({open, onClose, localEngines = [], initialAudio = null, initialExampleText = null, onCreated}: LocalVoiceModalProps) {
    const {t} = useTranslation();
    const {props} = usePage();
    const {data, setData, post, processing, errors, reset} = useForm<{
        name: string;
        example_text: string;
        description: string;
        language: string;
        tags: string;
        reference_audio: File | null;
        avatar: File | null;
        local_engine: string;
        replicate_fish: boolean;
    }>({
        name: '',
        example_text: '',
        description: '',
        language: 'pt-BR',
        tags: '',
        reference_audio: null,
        avatar: null,
        local_engine: '',
        replicate_fish: false,
    });

    const fileInputRef = useRef<HTMLInputElement>(null);
    const avatarInputRef = useRef<HTMLInputElement>(null);
    const [fileError, setFileError] = useState<string | null>(null);
    // Declaração legal de direitos sobre a voz — mesma do modal "Clonar Voz"
    // (mesma chave i18n): reexigida a cada abertura
    const [rightsConfirmed, setRightsConfirmed] = useState(false);

    useEffect(() => {
        if (open) {
            reset();
            setFileError(null);
            setRightsConfirmed(false);
            // Candidata do voice design: áudio já vem anexado (bloco de
            // upload/gravar fica oculto — regra do dono, 09/11/2026) e o
            // texto que gerou a candidata entra como "Texto do clipe"
            if (initialAudio) setData('reference_audio', initialAudio);
            if (initialAudio && initialExampleText) setData('example_text', initialExampleText);
        }
    }, [open, reset, initialAudio, initialExampleText]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!data.reference_audio) {
            setFileError(t('local_voice.file_error'));
            return;
        }
        setFileError(null);

        post(route('voices.storeLocal'), {
            preserveScroll: true,
            forceFormData: true,
            // tags digitadas como "a, b, c" viram array no backend
            transform: (values) => ({
                ...values,
                tags: values.tags
                    .split(',')
                    .map((tag) => tag.trim())
                    .filter((tag) => tag !== '')
                    .slice(0, 20),
            }),
            onSuccess: async () => {
                // Replicação no Fish Audio: o resultado (ok ou falha) vai no
                // flash 'status' — mostrar antes de fechar
                if (data.replicate_fish && props.status) {
                    await appAlert(props.status);
                }
                onCreated ? onCreated() : onClose();
            },
        });
    };

    return (
        <Modal show={open} onClose={onClose} maxWidth="full" dark style={{ width: '50%', minWidth: '360px' }}>
            <form id="local-voice-modal" onSubmit={submit} className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <Mic size={20} className="text-sky-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('local_voice.title')}</h2>
                </div>

                <div className="mt-4 space-y-4">
                    <div>
                        <label htmlFor="local-voice-name" className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('local_voice.name_label')}
                        </label>
                        <input
                            id="local-voice-name"
                            type="text"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                            required
                            maxLength={100}
                        />
                        <InputError message={errors.name} className="mt-1"/>
                    </div>

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('local_voice.clip_label')}
                        </span>
                        {initialAudio ? (
                            // Clipe da candidata gerada por IA: sem upload
                            <div className="flex items-center gap-2 rounded-md border border-emerald-500/30 bg-emerald-500/5 px-3 py-2.5 text-xs text-emerald-300">
                                <Mic size={14}/>
                                {initialAudio.name} · {(initialAudio.size / 1024).toFixed(0)} KB
                            </div>
                        ) : (
                        <div className="flex items-stretch gap-2">
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                className="flex w-full flex-1 items-center gap-2 rounded-md border border-dashed border-white/15 bg-gray-900/50 px-3 py-3 text-sm text-gray-400 transition hover:border-sky-400/50 hover:text-white"
                            >
                                <Upload size={16} className="text-sky-400"/>
                                {data.reference_audio
                                    ? data.reference_audio.name
                                    : t('local_voice.choose_file')}
                            </button>
                            {/* Gravar a própria voz (até 2 min) → vira o clipe */}
                            <VoiceRecorderButton
                                onRecorded={(file) => {
                                    setData('reference_audio', file);
                                    setFileError(null);
                                }}
                            />
                        </div>
                        )}
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept=".mp3,.wav,.flac,.ogg,.m4a,audio/*"
                            className="hidden"
                            onChange={(e) => {
                                setData('reference_audio', e.target.files?.[0] ?? null);
                                setFileError(null);
                            }}
                        />
                        <InputError message={errors.reference_audio ?? fileError ?? undefined} className="mt-1"/>
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('local_voice.language_label')}
                            </span>
                            <LanguageSelect
                                id="local-voice-language"
                                value={data.language}
                                onChange={(value) => setData('language', value)}
                                emptyLabel={t('local_voice.language_none')}
                            />
                        </div>

                        <div>
                            <label htmlFor="local-voice-engine" className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('local_voice.engine_label')}
                            </label>
                            <select
                                id="local-voice-engine"
                                value={data.local_engine}
                                onChange={(e) => setData('local_engine', e.target.value)}
                                className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                            >
                                <option value="">{t('local_voice.engine_default')}</option>
                                {localEngines.map((engine) => (
                                    <option key={engine.id} value={engine.id}>
                                        {engine.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div>
                        <label htmlFor="local-voice-tags" className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('local_voice.tags_label')}
                        </label>
                        <input
                            id="local-voice-tags"
                            type="text"
                            value={data.tags}
                            onChange={(e) => setData('tags', e.target.value)}
                            placeholder={t('local_voice.tags_placeholder')}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                        />
                    </div>

                    <label className="flex cursor-pointer items-start gap-2 rounded-md border border-white/10 bg-gray-900/50 px-3 py-2.5 transition hover:border-sky-400/40">
                        <input
                            type="checkbox"
                            checked={data.replicate_fish}
                            onChange={(e) => setData('replicate_fish', e.target.checked)}
                            className="mt-0.5 h-4 w-4 shrink-0 accent-sky-500"
                        />
                        <span className="flex flex-col gap-0.5">
                            <span className="text-sm text-white">{t('local_voice.replicate_fish_label')}</span>
                            <span className="text-xs text-gray-500">{t('local_voice.replicate_fish_hint')}</span>
                        </span>
                    </label>

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('local_voice.avatar_label')}
                        </span>
                        <div className="flex items-center gap-3 rounded-md border border-white/10 bg-gray-900/50 px-3 py-2.5">
                            {data.avatar ? (
                                <img src={URL.createObjectURL(data.avatar)} alt="" className="h-10 w-10 rounded-full object-cover"/>
                            ) : (
                                <span className="flex h-10 w-10 items-center justify-center rounded-full bg-emerald-500/20 text-sm font-semibold text-emerald-400">
                                    <ImageIcon size={14}/>
                                </span>
                            )}
                            <span className="flex-1 truncate text-xs text-gray-500">
                                {data.avatar ? data.avatar.name : t('local_voice.avatar_hint')}
                            </span>
                            <input
                                ref={avatarInputRef}
                                type="file"
                                accept="image/*"
                                className="hidden"
                                onChange={(e) => setData('avatar', e.target.files?.[0] ?? null)}
                            />
                            <button
                                type="button"
                                onClick={() => avatarInputRef.current?.click()}
                                className="rounded-md px-2 py-1 text-xs text-gray-300 transition hover:bg-white/10"
                            >
                                {t('local_voice.avatar_change')}
                            </button>
                        </div>
                        <InputError message={errors.avatar} className="mt-1"/>
                    </div>

                    <div>
                        <label htmlFor="local-voice-example" className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('local_voice.example_text_label')}
                        </label>
                        <textarea
                            id="local-voice-example"
                            value={data.example_text}
                            onChange={(e) => setData('example_text', e.target.value)}
                            rows={2}
                            placeholder={t('local_voice.example_text_placeholder')}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                            maxLength={1000}
                        />
                    </div>

                    <div>
                        <label htmlFor="local-voice-description" className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('local_voice.description_label')}
                        </label>
                        <input
                            id="local-voice-description"
                            type="text"
                            value={data.description}
                            onChange={(e) => setData('description', e.target.value)}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                            maxLength={2000}
                        />
                    </div>

                    <label className="flex items-start gap-2.5 rounded-md border border-amber-500/30 bg-amber-500/5 px-3 py-2.5 text-xs text-gray-300">
                        <input
                            type="checkbox"
                            checked={rightsConfirmed}
                            onChange={(e) => setRightsConfirmed(e.target.checked)}
                            required
                            className="mt-0.5 rounded border-gray-600 bg-gray-800 text-sky-500"
                        />
                        <span>{t('clone_voice.rights_confirm')}</span>
                    </label>
                </div>

                <div className="mt-6 flex justify-end gap-3 border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={processing}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white disabled:opacity-40"
                    >
                        {t('local_voice.cancel')}
                    </button>
                    <PrimaryButton
                        type="submit"
                        disabled={processing || !rightsConfirmed}
                        title={rightsConfirmed ? undefined : t('clone_voice.rights_required')}
                        className="!bg-sky-500 !text-gray-950"
                    >
                        {processing ? t('local_voice.sending') : t('local_voice.submit')}
                    </PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
