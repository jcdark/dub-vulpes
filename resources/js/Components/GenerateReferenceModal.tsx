import Modal from '@/Components/Modal';
import LanguageSelect from '@/Components/LanguageSelect';
import { appAlert } from '@/Components/Dialog';
import {Image as ImageIcon, Loader2, UserPlus} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import axios from 'axios';

/** De onde vem o áudio da nova voz de referência. */
export interface ReferenceSource {
    kind: 'fish' | 'elevenlabs' | 'local';
    fishVoiceId?: string;
    voiceId?: number;
}

interface GenerateReferenceModalProps {
    show: boolean;
    onClose: () => void;
    source: ReferenceSource;
    defaultTitle: string;
    defaultLanguage: string;
    sampleUrl: string | null;
    avatarUrl: string | null;
}

/**
 * "Gerar voz de referência" a partir de um card de voz: abre pré-preenchido
 * (título, áudio de referência e avatar) para o usuário ajustar o título e o
 * idioma (bandeira) antes de confirmar — o avatar também pode ser trocado.
 */
export default function GenerateReferenceModal({
    show,
    onClose,
    source,
    defaultTitle,
    defaultLanguage,
    sampleUrl,
    avatarUrl,
}: GenerateReferenceModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'generate_reference'});
    const [name, setName] = useState(defaultTitle);
    const [language, setLanguage] = useState(defaultLanguage);
    const [avatarFile, setAvatarFile] = useState<File | null>(null);
    const [avatarPreview, setAvatarPreview] = useState<string | null>(avatarUrl);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const avatarInputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (show) {
            setName(defaultTitle);
            setLanguage(defaultLanguage);
            setAvatarFile(null);
            setAvatarPreview(avatarUrl);
            setError(null);
        }
    }, [show, defaultTitle, defaultLanguage, avatarUrl]);

    // Object URL da troca de avatar: criada uma vez e revogada na troca/saída
    useEffect(() => {
        if (!avatarFile) return;
        const url = URL.createObjectURL(avatarFile);
        setAvatarPreview(url);

        return () => URL.revokeObjectURL(url);
    }, [avatarFile]);

    const submit = async () => {
        if (saving) return;
        if (!name.trim()) {
            setError(t('error_name'));
            return;
        }

        setSaving(true);
        setError(null);

        try {
            const formData = new FormData();
            formData.append('name', name.trim());
            if (language !== '') formData.append('language', language);
            if (source.kind === 'fish' && source.fishVoiceId) {
                formData.append('fish_voice_id', source.fishVoiceId);
            } else if (source.voiceId !== undefined) {
                formData.append('voice_id', String(source.voiceId));
            }
            if (avatarFile) formData.append('avatar', avatarFile);

            const endpoint = source.kind === 'fish'
                ? route('referenceVoices.fromFish')
                : source.kind === 'elevenlabs'
                    ? route('referenceVoices.fromElevenLabs')
                    : route('referenceVoices.fromLocal');

            const {data} = await axios.post(endpoint, formData, {
                headers: {'Content-Type': 'multipart/form-data'},
            });

            await appAlert(data?.message ?? t('created'), {success: true, title: t('title')});
            window.location.reload();
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            const firstError = response?.errors
                ? Object.values(response.errors)[0]?.[0]
                : undefined;
            setError(firstError ?? response?.message ?? t('error'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="md" dark>
            <div id="generate-reference-modal" className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <UserPlus size={20} className="text-emerald-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('title')}</h2>
                </div>

                <div className="mt-4 space-y-4">
                    <label className="block">
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('name_label')}
                        </span>
                        <input
                            id="generate-reference-name"
                            type="text"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            maxLength={120}
                            autoFocus
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        />
                    </label>

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('language_label')}
                        </span>
                        <LanguageSelect
                            id="generate-reference-language"
                            value={language}
                            onChange={setLanguage}
                            emptyLabel={t('language_none')}
                        />
                    </div>

                    {sampleUrl && (
                        <div>
                            <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('audio_label')}
                            </span>
                            <div className="rounded-md border border-white/10 bg-gray-900/50 p-2.5">
                                <audio controls preload="none" src={sampleUrl} className="h-9 w-full"/>
                            </div>
                        </div>
                    )}

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('avatar_label')}
                        </span>
                        <div className="flex items-center gap-3 rounded-md border border-white/10 bg-gray-900/50 px-3 py-2.5">
                            {avatarPreview ? (
                                <img src={avatarPreview} alt={name} className="h-10 w-10 rounded-full object-cover"/>
                            ) : (
                                <span className="flex h-10 w-10 items-center justify-center rounded-full bg-sky-500/20 text-sm font-semibold text-sky-400">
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
                        className="inline-flex items-center gap-2 rounded-md bg-emerald-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-emerald-400 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {saving && <Loader2 size={14} className="animate-spin"/>}
                        {saving ? t('creating') : t('submit')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
