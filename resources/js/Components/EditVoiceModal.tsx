import { X } from 'lucide-react';
import { FormEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { FishVoice } from '@/Pages/Voices/Index';

interface Props {
    voice: FishVoice;
    onClose: () => void;
}

export default function EditVoiceModal({ voice, onClose }: Props) {
    const { t } = useTranslation();
    const [title, setTitle] = useState(voice.title);
    const [description, setDescription] = useState(voice.description ?? '');
    const [visibility, setVisibility] = useState('private');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [submitting, setSubmitting] = useState(false);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setErrors({});
        setSubmitting(true);

        try {
            const response = await fetch(route('voices.update', voice._id), {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
                body: JSON.stringify({
                    title,
                    description,
                    visibility,
                }),
            });

            const json = await response.json();

            if (!response.ok) {
                setErrors(json.errors ?? { api: json.message ?? t('edit_voice.update_error') });
                return;
            }

            onClose();
            window.location.reload();
        } catch {
            setErrors({ api: t('edit_voice.server_error') });
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4" onClick={onClose}>
            <div
                className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl border border-white/10 bg-gray-900 p-6"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="mb-4 flex items-center justify-between">
                    <h2 className="text-lg font-semibold text-white">{t('edit_voice.title')}</h2>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-full p-1 text-gray-400 transition hover:bg-white/10 hover:text-white"
                    >
                        <X size={18} />
                    </button>
                </div>

                <form onSubmit={submit} className="flex flex-col gap-4">
                    <label className="flex flex-col gap-1">
                        <span className="text-xs font-medium text-gray-300">{t('edit_voice.name_label')}</span>
                        <input
                            type="text"
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            required
                            className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                        />
                    </label>

                    <label className="flex flex-col gap-1">
                        <span className="text-xs font-medium text-gray-300">{t('edit_voice.description_label')}</span>
                        <textarea
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            rows={3}
                            className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                        />
                    </label>

                    <label className="flex flex-col gap-1">
                        <span className="text-xs font-medium text-gray-300">{t('edit_voice.type_label')}</span>
                        <select
                            value={visibility}
                            onChange={(e) => setVisibility(e.target.value)}
                            className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                        >
                            <option value="public">{t('edit_voice.visibility_public')}</option>
                            <option value="private">{t('edit_voice.visibility_private')}</option>
                            <option value="unlist">{t('edit_voice.visibility_unlisted')}</option>
                        </select>
                    </label>

                    {Object.keys(errors).length > 0 && (
                        <div className="rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-400">
                            {Object.values(errors).map((err, i) => (
                                <p key={i}>{err}</p>
                            ))}
                        </div>
                    )}

                    <div className="flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-md border border-gray-700 px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                        >
                            {t('edit_voice.cancel')}
                        </button>
                        <button
                            type="submit"
                            disabled={submitting}
                            className="rounded-md bg-sky-500 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {submitting ? t('edit_voice.saving') : t('edit_voice.save')}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
