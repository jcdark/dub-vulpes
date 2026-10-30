import Modal from '@/Components/Modal';
import LanguageSelect from '@/Components/LanguageSelect';
import { appAlert } from '@/Components/Dialog';
import {FileAudio, Image as ImageIcon, Loader2, Mic} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import axios from 'axios';

/** Dados da voz local (tabela voices) exibidos no card. */
export interface LocalVoiceCardInfo {
    id: number;
    name: string;
    description: string | null;
    language: string | null;
    exampleText: string | null;
    avatarUrl: string | null;
    /** Clipe de referência servido por /storage — play para conferir a transcrição. */
    referenceAudioUrl: string | null;
}

interface LocalVoiceEditModalProps {
    voice: LocalVoiceCardInfo;
    onClose: () => void;
}

/**
 * Edição de voz canônica local: nome, descrição, idioma (bandeira PT-BR/PT-PT
 * etc.), texto de exemplo e avatar — grava direto na tabela voices.
 */
export default function LocalVoiceEditModal({voice, onClose}: LocalVoiceEditModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'local_voice'});
    const [name, setName] = useState(voice.name);
    const [description, setDescription] = useState(voice.description ?? '');
    const [language, setLanguage] = useState(voice.language ?? '');
    const [exampleText, setExampleText] = useState(voice.exampleText ?? '');
    const [avatarFile, setAvatarFile] = useState<File | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // Transcrição do clipe (WhisperX na fila): preenche o texto de exemplo —
    // o MESMO texto que Drama-3/Fish Speech usam como referência in-context
    const [transcribing, setTranscribing] = useState(false);
    const avatarInputRef = useRef<HTMLInputElement>(null);
    const [avatarPreview, setAvatarPreview] = useState<string | null>(voice.avatarUrl);

    useEffect(() => {
        if (!avatarFile) return;
        const url = URL.createObjectURL(avatarFile);
        setAvatarPreview(url);

        return () => URL.revokeObjectURL(url);
    }, [avatarFile]);

    /** Transcreve o clipe na fila e preenche o campo com o texto devolvido. */
    const transcribe = async () => {
        if (transcribing) return;

        setTranscribing(true);
        setError(null);

        try {
            await axios.post(route('voices.transcribeReference', voice.id));

            // Polling do status na fila (WhisperX no clipe — segundos a ~1 min)
            for (;;) {
                await new Promise((resolve) => window.setTimeout(resolve, 2000));
                const {data} = await axios.get(route('voices.transcribeReference.status', voice.id));
                if (data.status === 'done') {
                    setExampleText(String(data.example_text ?? ''));
                    break;
                }
                if (data.status === 'failed') {
                    setError(data.error ?? t('transcribe_error'));
                    break;
                }
            }
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            setError(response?.message ?? t('transcribe_error'));
        } finally {
            setTranscribing(false);
        }
    };

    const submit = async () => {
        if (saving) return;
        if (!name.trim()) {
            setError(t('name_error'));
            return;
        }

        setSaving(true);
        setError(null);

        try {
            const formData = new FormData();
            formData.append('_method', 'PATCH');
            formData.append('name', name.trim());
            formData.append('description', description);
            formData.append('example_text', exampleText);
            formData.append('language', language);
            if (avatarFile) formData.append('avatar', avatarFile);

            const {data} = await axios.post(route('voices.updateLocal', voice.id), formData, {
                headers: {'Content-Type': 'multipart/form-data'},
            });

            await appAlert(data?.message ?? t('updated'), {success: true});
            window.location.reload();
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            const firstError = response?.errors
                ? Object.values(response.errors)[0]?.[0]
                : undefined;
            setError(firstError ?? response?.message ?? t('update_error'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal show onClose={onClose} maxWidth="lg" dark>
            <div id="local-voice-edit-modal" className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <Mic size={20} className="text-sky-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('edit_title')}</h2>
                </div>

                <div className="mt-4 space-y-4">
                    <label className="block">
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('name_label')}
                        </span>
                        <input
                            id="local-voice-edit-name"
                            type="text"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            maxLength={100}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        />
                    </label>

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('language_label')}
                        </span>
                        <LanguageSelect
                            id="local-voice-edit-language"
                            value={language}
                            onChange={setLanguage}
                            emptyLabel={t('language_none')}
                        />
                    </div>

                    <label className="block">
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('description_label')}
                        </span>
                        <textarea
                            id="local-voice-edit-description"
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            rows={2}
                            maxLength={2000}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        />
                    </label>

                    {/* Clipe de referência: ouvir antes de conferir/editar a transcrição */}
                    {voice.referenceAudioUrl && (
                        <div>
                            <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('reference_clip')}
                            </span>
                            <audio
                                controls
                                preload="none"
                                src={voice.referenceAudioUrl}
                                className="h-9 w-full"
                            />
                        </div>
                    )}

                    <div>
                        <div className="mb-1 flex items-center justify-between gap-2">
                            <span className="block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('example_text_label')}
                            </span>
                            <button
                                type="button"
                                onClick={() => void transcribe()}
                                disabled={transcribing || saving}
                                className="inline-flex shrink-0 items-center gap-1.5 rounded-md px-2 py-1 text-xs text-sky-300 transition hover:bg-sky-500/10 disabled:cursor-not-allowed disabled:opacity-40"
                            >
                                {transcribing
                                    ? <Loader2 size={12} className="animate-spin"/>
                                    : <FileAudio size={12}/>}
                                {transcribing ? t('transcribing') : t('transcribe_audio')}
                            </button>
                        </div>
                        <textarea
                            id="local-voice-edit-example"
                            value={exampleText}
                            onChange={(e) => setExampleText(e.target.value)}
                            rows={2}
                            maxLength={1000}
                            placeholder={t('example_text_placeholder')}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                        />
                    </div>

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('avatar_label')}
                        </span>
                        <div className="flex items-center gap-3 rounded-md border border-white/10 bg-gray-900/50 px-3 py-2.5">
                            {avatarPreview ? (
                                <img src={avatarPreview} alt={name} className="h-10 w-10 rounded-full object-cover"/>
                            ) : (
                                <span className="flex h-10 w-10 items-center justify-center rounded-full bg-emerald-500/20 text-sm font-semibold text-emerald-400">
                                    {name.slice(0, 1).toUpperCase()}
                                </span>
                            )}
                            <span className="flex-1 truncate text-xs text-gray-500">
                                {avatarFile ? avatarFile.name : t('avatar_current')}
                            </span>
                            <input
                                ref={avatarInputRef}
                                type="file"
                                accept="image/*"
                                className="hidden"
                                onChange={(e) => setAvatarFile(e.target.files?.[0] ?? null)}
                            />
                            <button
                                type="button"
                                onClick={() => avatarInputRef.current?.click()}
                                className="flex items-center gap-1.5 rounded-md px-2 py-1 text-xs text-gray-300 transition hover:bg-white/10"
                            >
                                <ImageIcon size={13}/>
                                {t('avatar_change')}
                            </button>
                        </div>
                    </div>

                    {error && (
                        <p className="rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
                            {error}
                        </p>
                    )}
                </div>

                <div className="mt-6 flex justify-end gap-3 border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={saving}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white disabled:opacity-40"
                    >
                        {t('cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={() => void submit()}
                        disabled={saving}
                        className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {saving && <Loader2 size={14} className="animate-spin"/>}
                        {saving ? t('saving_edit') : t('save_edit')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
