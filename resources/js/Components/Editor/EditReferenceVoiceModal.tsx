import {Loader2, Plus, Trash2, X} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import axios from 'axios';
import {useTranslation} from 'react-i18next';
import LanguageSelect from '@/Components/LanguageSelect';
import {appAlert, appConfirm} from '@/Components/Dialog';

export interface ReferenceVoiceSegment {
    name: string;
    start: number;
    end: number;
}

export interface EditableReferenceVoice {
    id: number;
    name: string;
    language?: string | null;
    avatar_url: string | null;
    audio_url: string | null;
    duration?: number | null;
    segments?: ReferenceVoiceSegment[] | null;
}

interface Props {
    show: boolean;
    voice: EditableReferenceVoice | null;
    onClose: () => void;
    /** Recebe a voz atualizada (nome/idioma/avatar) após salvar. */
    onSaved?: (voice: Partial<EditableReferenceVoice>) => void;
}

/**
 * Edição completa de uma voz de referência (pedido do dono, 16/11/2026):
 * nome, idioma, IMAGEM e gestão dos AUDIOS da referência — cada segmento
 * pode ser removido (re-monta o arquivo no backend) e novos áudios entram
 * via upload, sempre respeitando o teto de 60 s. Compartilhado entre a
 * página Vozes e os modais de referência.
 */
export default function EditReferenceVoiceModal({show, voice, onClose, onSaved}: Props) {
    const {t} = useTranslation();
    const [name, setName] = useState('');
    const [language, setLanguage] = useState('');
    const [avatarFile, setAvatarFile] = useState<File | null>(null);
    const [avatarPreview, setAvatarPreview] = useState<string | null>(null);
    const [segments, setSegments] = useState<ReferenceVoiceSegment[]>([]);
    const [audioVersion, setAudioVersion] = useState(0);
    const [saving, setSaving] = useState(false);
    const [audioBusy, setAudioBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const avatarInputRef = useRef<HTMLInputElement | null>(null);
    const audioInputRef = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        if (!show || !voice) return;
        setName(voice.name);
        setLanguage(voice.language ?? '');
        setAvatarFile(null);
        setAvatarPreview(voice.avatar_url);
        setSegments(voice.segments ?? []);
        setAudioVersion((v) => v + 1);
        setError(null);
    }, [show, voice]);

    if (!show || !voice) return null;

    const total = segments.reduce((sum, segment) => sum + Math.max(0, segment.end - segment.start), 0);
    const complete = total >= 60;

    const refreshFrom = (data: {segments?: ReferenceVoiceSegment[]; duration?: number; audio_url?: string}) => {
        if (data.segments) setSegments(data.segments);
        setAudioVersion((v) => v + 1);
        void data.duration;
        void data.audio_url;
    };

    const saveData = async () => {
        if (saving || name.trim() === '') return;
        setSaving(true);
        setError(null);
        try {
            const form = new FormData();
            form.append('name', name.trim());
            if (language !== '') form.append('language', language);
            if (avatarFile) form.append('avatar', avatarFile);
            const {data} = await axios.post(
                route('referenceVoices.update', voice.id),
                form,
                {headers: {'X-HTTP-Method-Override': 'PATCH'}},
            );
            onSaved?.(data?.voice ?? {id: voice.id, name: name.trim(), language, avatar_url: data?.voice?.avatar_url});
            onClose();
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            setError(response?.message ?? t('voices.reference_update_error'));
        } finally {
            setSaving(false);
        }
    };

    const addAudio = async (event: React.ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        if (audioInputRef.current) audioInputRef.current.value = '';
        if (!file || audioBusy) return;
        setAudioBusy(true);
        setError(null);
        try {
            const form = new FormData();
            form.append('audio', file);
            const {data} = await axios.post(route('referenceVoices.addAudio', voice.id), form);
            refreshFrom(data);
            await appAlert(data?.message ?? t('append_reference.done'), {success: true});
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            await appAlert(response?.message ?? t('append_reference.error'), {danger: true});
        } finally {
            setAudioBusy(false);
        }
    };

    const removeSegment = async (index: number) => {
        if (audioBusy) return;
        const segment = segments[index];
        const confirmed = await appConfirm(
            t('voices.reference_remove_confirm', {name: segment?.name ?? ''}),
            {danger: true, confirmLabel: t('voices.reference_remove_button')},
        );
        if (!confirmed) return;

        setAudioBusy(true);
        setError(null);
        try {
            const {data} = await axios.delete(route('referenceVoices.removeSegment', [voice.id, index]));
            refreshFrom(data);
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            await appAlert(response?.message ?? t('append_reference.error'), {danger: true});
        } finally {
            setAudioBusy(false);
        }
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4" onClick={onClose}>
            <div
                className="flex max-h-[85vh] w-[440px] flex-col overflow-hidden rounded-xl border border-white/10 bg-gray-900"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-center justify-between border-b border-white/10 px-5 py-4">
                    <h2 className="text-sm font-semibold text-white">{t('voices.reference_edit_title')}</h2>
                    <button type="button" onClick={onClose} className="rounded-full p-1 text-gray-400 transition hover:bg-white/10 hover:text-white">
                        <X size={16}/>
                    </button>
                </div>

                <div className="flex flex-col gap-4 overflow-y-auto p-5">
                    <div className="flex items-center gap-3">
                        {avatarPreview ? (
                            <img src={avatarPreview} alt="" className="h-12 w-12 rounded-full object-cover"/>
                        ) : (
                            <span className="flex h-12 w-12 items-center justify-center rounded-full bg-gray-800 text-sm text-gray-400">
                                {name.slice(0, 1).toUpperCase()}
                            </span>
                        )}
                        <button
                            type="button"
                            onClick={() => avatarInputRef.current?.click()}
                            className="rounded-md border border-white/10 px-2 py-1 text-xs text-gray-300 transition hover:bg-white/10 hover:text-white"
                        >
                            {t('voices.reference_change_image')}
                        </button>
                        {avatarFile && (
                            <span className="text-xs text-emerald-300">{t('voices.reference_image_picked')}</span>
                        )}
                        <input
                            ref={avatarInputRef}
                            type="file"
                            accept="image/*"
                            className="hidden"
                            onChange={(e) => {
                                const file = e.target.files?.[0] ?? null;
                                setAvatarFile(file);
                                setAvatarPreview(file ? URL.createObjectURL(file) : voice.avatar_url);
                            }}
                        />
                    </div>

                    <label className="flex flex-col gap-1">
                        <span className="text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('voices.reference_name_label')}
                        </span>
                        <input
                            type="text"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            maxLength={120}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        />
                    </label>

                    <div className="flex flex-col gap-1">
                        <span className="text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('local_voice.language_label')}
                        </span>
                        <LanguageSelect
                            value={language}
                            onChange={setLanguage}
                            emptyLabel={t('local_voice.language_none')}
                        />
                    </div>

                    <div className="flex flex-col gap-2 rounded-md border border-white/10 bg-gray-900/50 p-3">
                        <div className="flex items-center justify-between">
                            <span className="text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('voices.reference_audio_label')}
                            </span>
                            <span className={`text-xs ${complete ? 'text-amber-400' : 'text-gray-400'}`}>
                                {Math.round(total)}s/60s
                            </span>
                        </div>

                        {voice.audio_url && (
                            <audio
                                controls
                                preload="metadata"
                                key={audioVersion}
                                src={`${voice.audio_url}${voice.audio_url.includes('?') ? '&' : '?'}v=${audioVersion}`}
                                className="h-8 w-full"
                            />
                        )}

                        <div className="flex flex-col gap-1">
                            {segments.length === 0 && (
                                <p className="text-xs text-gray-500">{t('voices.reference_no_audio')}</p>
                            )}
                            {segments.map((segment, index) => (
                                <div key={`${segment.start}-${segment.end}`} className="flex items-center gap-2 rounded-md border border-white/10 px-2 py-1.5">
                                    <span className="flex-1 truncate text-xs text-gray-300">
                                        {segment.name}
                                    </span>
                                    <span className="text-[10px] text-gray-500">
                                        {Math.round(segment.end - segment.start)}s
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => void removeSegment(index)}
                                        disabled={audioBusy}
                                        title={t('voices.reference_remove_button')}
                                        className="rounded p-1 text-gray-500 transition hover:bg-red-500/10 hover:text-red-400 disabled:opacity-40"
                                    >
                                        <Trash2 size={12}/>
                                    </button>
                                </div>
                            ))}
                        </div>

                        {!complete && (
                            <button
                                type="button"
                                onClick={() => audioInputRef.current?.click()}
                                disabled={audioBusy}
                                className="flex items-center justify-center gap-2 rounded-md border border-dashed border-white/15 px-3 py-2 text-xs text-gray-400 transition hover:border-sky-400/50 hover:text-sky-300 disabled:opacity-40"
                            >
                                {audioBusy ? <Loader2 size={12} className="animate-spin"/> : <Plus size={12}/>}
                                {t('voices.reference_add_audio')}
                            </button>
                        )}
                        {complete && (
                            <p className="text-[11px] text-amber-400/90">{t('append_reference.limit_reached')}</p>
                        )}
                        <input
                            ref={audioInputRef}
                            type="file"
                            accept=".mp3,.wav,.flac,.ogg,.m4a,audio/*"
                            className="hidden"
                            onChange={(e) => void addAudio(e)}
                        />
                    </div>

                    {error && (
                        <p className="rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-300">
                            {error}
                        </p>
                    )}
                </div>

                <div className="flex justify-end gap-2 border-t border-white/10 px-5 py-4">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={saving}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white disabled:opacity-40"
                    >
                        {t('local_voice.cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={() => void saveData()}
                        disabled={saving || name.trim() === ''}
                        className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:opacity-50"
                    >
                        {saving ? <Loader2 size={14} className="animate-spin"/> : null}
                        {saving ? t('voices.reference_saving') : t('voices.reference_save')}
                    </button>
                </div>
            </div>
        </div>
    );
}
