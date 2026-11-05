import { X } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import axios from 'axios';
import LanguageSelect from '@/Components/LanguageSelect';
import VoiceRecorderButton from '@/Components/VoiceRecorderButton';

interface Props {
    open: boolean;
    onClose: () => void;
}

interface TtsEngineOption {
    id: string;
    label: string;
    kind: 'local' | 'cloud' | string;
    configured: boolean;
    status: string | null;
}

const COMMON_TAGS = ['male', 'female', 'pt', 'en', 'es', 'ja', 'zh', 'anime', 'game', 'narration'];

export default function CloneVoiceModal({ open, onClose }: Props) {
    const { t } = useTranslation();
    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [visibility, setVisibility] = useState('private');
    const [tags, setTags] = useState<string[]>([]);
    const [newTag, setNewTag] = useState('');
    // Idioma da voz (mesmo select do modal "Nova Voz Local") — persiste no
    // registro local da voz
    const [language, setLanguage] = useState('pt-BR');
    const [voices, setVoices] = useState<File[]>([]);
    const [coverImage, setCoverImage] = useState<File | null>(null);
    const [enhance, setEnhance] = useState(true);
    const [generateSample, setGenerateSample] = useState(false);
    // Declaração legal de direitos sobre a voz clonada — reexigida a cada
    // abertura do modal (não fica marcada de uma vez para as seguintes)
    const [rightsConfirmed, setRightsConfirmed] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [submitting, setSubmitting] = useState(false);
    const formRef = useRef<HTMLFormElement | null>(null);

    // Motor em que a voz será gerada (engines TTS do sistema, locais + nuvem)
    const [engines, setEngines] = useState<TtsEngineOption[]>([]);
    const [engineId, setEngineId] = useState('');

    useEffect(() => {
        if (!open) return;

        setRightsConfirmed(false);

        axios
            .get(route('tts.engines'))
            .then(({ data }) => {
                const list = (data.engines ?? []) as TtsEngineOption[];
                setEngines(list);
                setEngineId((current) => {
                    // Padrão = "Todos os Modelos" (value vazio): sem motor
                    // preferido, a voz fica utilizável em todos. Só valida a
                    // seleção do usuário se ele escolheu um motor específico
                    if (current && list.some((engine) => engine.id === current)) return current;
                    return '';
                });
            })
            .catch(() => setEngines([]));
    }, [open]);

    if (!open) return null;

    const engineOptionLabel = (engine: TtsEngineOption) => {
        const suffix = engine.kind === 'cloud'
            ? (engine.configured ? t('clone_voice.engine_cloud') : t('clone_voice.engine_no_key'))
            : (engine.status === 'ready' ? t('clone_voice.engine_loaded') : t('clone_voice.engine_local'));
        return `${engine.label} ${suffix}`;
    };

    const toggleTag = (tag: string) => {
        setTags((prev) => (prev.includes(tag) ? prev.filter((item) => item !== tag) : [...prev, tag]));
    };

    const addTag = () => {
        const tag = newTag.trim().toLowerCase();
        if (tag && !tags.includes(tag)) setTags((prev) => [...prev, tag]);
        setNewTag('');
    };

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setErrors({});
        setSubmitting(true);

        const data = new FormData();
        data.append('title', title);
        data.append('description', description);
        data.append('visibility', visibility);
        data.append('language', language);
        if (engineId) data.append('engine', engineId);
        tags.forEach((tag) => data.append('tags[]', tag));
        voices.forEach((file) => data.append('voices[]', file));
        if (coverImage) data.append('cover_image', coverImage);
        data.append('enhance_audio_quality', enhance ? '1' : '0');
        data.append('generate_sample', generateSample ? '1' : '0');
        data.append('_method', 'POST');

        try {
            const response = await fetch(route('voices.clone'), {
                method: 'POST',
                body: data,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
            });

            const json = await response.json();

            if (!response.ok) {
                setErrors(json.errors ?? { api: json.message ?? t('clone_voice.create_error') });
                return;
            }

            onClose();
            window.location.reload();
        } catch {
            setErrors({ api: t('clone_voice.server_error') });
        } finally {
            setSubmitting(false);
        }
    };

    return (
        // Fechamento só pelos botões (X/Cancelar): o clique fora não fecha
        // mais — evita perder o preenchimento com um clique acidental
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4">
            <div
                className="max-h-[90vh] w-[60%] min-w-[340px] overflow-y-auto rounded-xl border border-white/10 bg-gray-900 p-6 pb-8"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="mb-4 flex items-center justify-between">
                    <h2 className="text-lg font-semibold text-white">{t('clone_voice.title')}</h2>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-full p-1 text-gray-400 transition hover:bg-white/10 hover:text-white"
                    >
                        <X size={18} />
                    </button>
                </div>

                <form ref={formRef} onSubmit={submit} className="flex flex-col gap-4">
                    <label className="flex flex-col gap-1">
                        <span className="text-xs font-medium text-gray-300">{t('clone_voice.title_label')}</span>
                        <input
                            type="text"
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            required
                            className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                        />
                    </label>

                    <label className="flex flex-col gap-1">
                        <span className="text-xs font-medium text-gray-300">{t('clone_voice.description_label')}</span>
                        <textarea
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            rows={2}
                            className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                        />
                    </label>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <label className="flex flex-col gap-1">
                            <span className="text-xs font-medium text-gray-300">{t('local_voice.language_label')}</span>
                            <LanguageSelect
                                id="clone-voice-language"
                                value={language}
                                onChange={setLanguage}
                                emptyLabel={t('local_voice.language_none')}
                            />
                        </label>

                        <label className="flex flex-col gap-1">
                            <span className="text-xs font-medium text-gray-300">{t('clone_voice.engine_label')}</span>
                            <select
                                id="clone-engine-select"
                                value={engineId}
                                onChange={(e) => setEngineId(e.target.value)}
                                className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                            >
                                <option value="">{t('clone_voice.engine_all')}</option>
                                {engines.map((engine) => (
                                    <option key={engine.id} value={engine.id}>
                                        {engineOptionLabel(engine)}
                                    </option>
                                ))}
                            </select>
                            <span className="text-[10px] text-gray-500">
                                {t('clone_voice.engine_hint')}
                            </span>
                        </label>

                        <label className="flex flex-col gap-1">
                            <span className="text-xs font-medium text-gray-300">{t('clone_voice.visibility_label')}</span>
                            <select
                                value={visibility}
                                onChange={(e) => setVisibility(e.target.value)}
                                className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                            >
                                <option value="private">{t('clone_voice.visibility_private')}</option>
                                <option value="unlist">{t('clone_voice.visibility_unlisted')}</option>
                                <option value="public">{t('clone_voice.visibility_public')}</option>
                            </select>
                            {visibility === 'public' && (
                                <span className="text-[10px] text-amber-400">
                                    {t('clone_voice.public_requires_cover')}
                                </span>
                            )}
                        </label>
                    </div>

                    <div className="flex flex-col gap-1">
                        <span className="text-xs font-medium text-gray-300">{t('clone_voice.tags_label')}</span>
                        <div className="flex flex-wrap gap-1.5">
                            {COMMON_TAGS.map((tag) => (
                                <button
                                    key={tag}
                                    type="button"
                                    onClick={() => toggleTag(tag)}
                                    className={`rounded-full px-2.5 py-1 text-xs transition ${
                                        tags.includes(tag)
                                            ? 'bg-sky-500 text-white'
                                            : 'border border-gray-700 text-gray-400 hover:text-white'
                                    }`}
                                >
                                    {tag}
                                </button>
                            ))}
                        </div>
                        {tags.filter((tag) => !COMMON_TAGS.includes(tag)).length > 0 && (
                            <div className="flex flex-wrap gap-1.5">
                                {tags
                                    .filter((tag) => !COMMON_TAGS.includes(tag))
                                    .map((tag) => (
                                        <span
                                            key={tag}
                                            className="flex items-center gap-1 rounded-full bg-sky-500/20 px-2.5 py-1 text-xs text-sky-300"
                                        >
                                            {tag}
                                            <button
                                                type="button"
                                                onClick={() => toggleTag(tag)}
                                                className="text-sky-400 transition hover:text-white"
                                            >
                                                <X size={12} />
                                            </button>
                                        </span>
                                    ))}
                            </div>
                        )}
                        <div className="flex gap-1.5">
                            <input
                                type="text"
                                value={newTag}
                                onChange={(e) => setNewTag(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        addTag();
                                    }
                                }}
                                placeholder={t('clone_voice.add_tag_placeholder')}
                                className="flex-1 rounded-md border-gray-700 bg-gray-800 px-3 py-1.5 text-xs text-white focus:border-sky-500 focus:ring-sky-500"
                            />
                            <button
                                type="button"
                                onClick={addTag}
                                className="rounded-md border border-gray-700 px-3 text-xs text-gray-300 hover:text-white"
                            >
                                +
                            </button>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label className="flex flex-col gap-1">
                            <span className="text-xs font-medium text-gray-300">
                                {t('clone_voice.reference_audios_label')}
                            </span>
                            <div className="flex items-center gap-2">
                                <input
                                    type="file"
                                    accept="audio/*"
                                    multiple
                                    onChange={(e) => setVoices([...(e.target.files ?? [])])}
                                    // A gravação pelo microfone já entrega o
                                    // arquivo: o input nativo não pode travar
                                    // o submit com required nesse caso.
                                    required={voices.length === 0}
                                    className="min-w-0 flex-1 text-xs text-gray-400 file:mr-3 file:rounded-md file:border-0 file:bg-sky-500 file:px-3 file:py-1.5 file:text-xs file:text-white"
                                />
                                {/* Gravar a própria voz (até 2 min) → soma às
                                    amostras de clonagem */}
                                <VoiceRecorderButton
                                    onRecorded={(file) => setVoices((current) => [...current, file])}
                                />
                            </div>
                        </label>

                        <label className="flex flex-col gap-1">
                            <span className="text-xs font-medium text-gray-300">
                                {visibility === 'public'
                                    ? t('clone_voice.cover_image_required')
                                    : t('clone_voice.cover_image_optional')}
                            </span>
                            <input
                                type="file"
                                accept="image/*"
                                onChange={(e) => setCoverImage(e.target.files?.[0] ?? null)}
                                className="text-xs text-gray-400 file:mr-3 file:rounded-md file:border-0 file:bg-sky-500 file:px-3 file:py-1.5 file:text-xs file:text-white"
                            />
                        </label>
                    </div>

                    <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
                        <label className="flex items-center gap-2 text-xs text-gray-300">
                            <input
                                type="checkbox"
                                checked={enhance}
                                onChange={(e) => setEnhance(e.target.checked)}
                                className="rounded border-gray-600 bg-gray-800 text-sky-500"
                            />
                            {t('clone_voice.enhance_quality')}
                        </label>
                        <label className="flex items-center gap-2 text-xs text-gray-300">
                            <input
                                type="checkbox"
                                checked={generateSample}
                                onChange={(e) => setGenerateSample(e.target.checked)}
                                className="rounded border-gray-600 bg-gray-800 text-sky-500"
                            />
                            {t('clone_voice.generate_sample')}
                        </label>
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
                            {t('clone_voice.cancel')}
                        </button>
                        <button
                            type="submit"
                            disabled={submitting || !rightsConfirmed}
                            title={rightsConfirmed ? undefined : t('clone_voice.rights_required')}
                            className="rounded-md bg-sky-500 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {submitting ? t('clone_voice.cloning') : t('clone_voice.submit')}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
