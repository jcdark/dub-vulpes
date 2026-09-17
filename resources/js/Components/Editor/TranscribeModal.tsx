import { appAlert } from '@/Components/Dialog';
import Modal from '@/Components/Modal';
import {Captions, CheckCircle2, Loader2} from 'lucide-react';
import {useEffect, useState} from 'react';
import {router} from '@inertiajs/react';
import axios from 'axios';
import {useTranslation} from 'react-i18next';

interface TranscribeModalProps {
    show: boolean;
    /** Perfil de hardware (cache fishdub.env_profile) para aviso de CPU. */
    envProfile: {profile?: string; gpu_name?: string | null; device_hint?: Record<string, string>} | null;
    /** Modelos Whisper já baixados no cache local (evita novo download). */
    downloadedModels?: string[];
    onClose: () => void;
    onStart: (model: string, language: string) => void;
}

// value/label são nomes técnicos dos modelos (hint traduzido via i18n)
const MODEL_OPTIONS = [
    {value: 'small', hintKey: 'model_hint_faster'},
    {value: 'medium', hintKey: 'model_hint_recommended'},
    {value: 'large-v3', hintKey: 'model_hint_best_quality'},
];

// value é código técnico; label traduzido via i18n
const LANGUAGE_OPTIONS = [
    {value: 'pt', labelKey: 'language_pt'},
    {value: 'en', labelKey: 'language_en'},
    {value: 'es', labelKey: 'language_es'},
    {value: 'fr', labelKey: 'language_fr'},
    {value: 'de', labelKey: 'language_de'},
    {value: 'it', labelKey: 'language_it'},
    {value: 'ja', labelKey: 'language_ja'},
    {value: 'ko', labelKey: 'language_ko'},
    {value: 'zh', labelKey: 'language_zh'},
    {value: 'auto', labelKey: 'language_auto'},
];

export default function TranscribeModal({show, envProfile, downloadedModels = [], onClose, onStart}: TranscribeModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'transcribe'});
    const [model, setModel] = useState('medium');
    const [language, setLanguage] = useState('pt');

    useEffect(() => {
        if (show) {
            // Default inteligente: medium baixado > primeiro baixado > medium
            setModel(downloadedModels.includes('medium')
                ? 'medium'
                : downloadedModels[0] ?? 'medium');
            setLanguage('pt');
        }
    }, [show, downloadedModels]);

    const whisperDevice = envProfile?.device_hint?.whisperx ?? 'cpu';
    const isDownloaded = (value: string) => downloadedModels.includes(value);

    return (
        <Modal show={show} onClose={onClose} maxWidth="lg" dark>
            <div id="transcribe-modal" className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <Captions size={20} className="text-sky-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('title')}</h2>
                </div>

                <p className="mt-4 text-sm text-gray-400">
                    {t('description')}
                </p>

                {downloadedModels.length > 0 && (
                    <p className="mt-3 flex items-center gap-1.5 rounded-md border border-emerald-500/30 bg-emerald-500/5 px-3 py-2 text-xs text-emerald-300">
                        <CheckCircle2 size={13}/>
                        {t('downloaded_models')}{' '}
                        <span className="font-semibold">{downloadedModels.join(', ')}</span>
                    </p>
                )}

                <div className="mt-5 grid grid-cols-2 gap-4">
                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('model_label')}
                        </span>
                        <select
                            value={model}
                            onChange={(e) => setModel(e.target.value)}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        >
                            {MODEL_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.value} — {t(option.hintKey)}
                                    {isDownloaded(option.value) ? t('already_downloaded') : ''}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('language_label')}
                        </span>
                        <select
                            value={language}
                            onChange={(e) => setLanguage(e.target.value)}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        >
                            {LANGUAGE_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {t(option.labelKey)}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                {whisperDevice === 'cpu' && (
                    <p className="mt-4 rounded-md border border-amber-500/30 bg-amber-500/5 px-3 py-2 text-xs text-amber-300">
                        {t('cpu_warning', {
                            gpu_suffix: envProfile?.gpu_name
                                ? ` ${t('gpu_no_accel', {gpu: envProfile.gpu_name})}`
                                : '',
                        })}
                    </p>
                )}

                <div className="mt-6 flex justify-end gap-3 border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                    >
                        {t('cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={() => onStart(model, language)}
                        className="rounded-md bg-sky-500 px-6 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400"
                    >
                        {t('start')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

interface ApplyTranscriptionModalProps {
    show: boolean;
    projectId: number;
    chapterId: number;
    transcriptionId: number | null;
    subtitleTracks: {id: number; name: string}[];
    onClose: () => void;
    onApplied: () => void;
}

export function ApplyTranscriptionModal({
    show,
    projectId,
    chapterId,
    transcriptionId,
    subtitleTracks,
    onClose,
    onApplied,
}: ApplyTranscriptionModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'transcribe'});
    const [trackId, setTrackId] = useState<string>('new');
    const [mode, setMode] = useState<'replace' | 'append'>('replace');
    const [applying, setApplying] = useState(false);

    useEffect(() => {
        if (show) {
            setTrackId('new');
            setMode('replace');
        }
    }, [show]);

    const submit = () => {
        if (transcriptionId === null || applying) return;
        setApplying(true);

        axios
            .post(
                route('chapters.transcription.apply', [projectId, chapterId, transcriptionId]),
                {
                    track_id: trackId === 'new' ? null : Number(trackId),
                    mode,
                },
            )
            .then(() => {
                onApplied();
                router.reload();
            })
            .catch((error) => {
                const message = error.response?.data?.message ?? t('apply.failed');
                appAlert(message);
            })
            .finally(() => setApplying(false));
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="lg" dark>
            <div id="transcription-apply-modal" className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <Captions size={20} className="text-sky-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('apply.title')}</h2>
                </div>

                <div className="mt-5 space-y-4">
                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('apply.target_track_label')}
                        </span>
                        <select
                            value={trackId}
                            onChange={(e) => setTrackId(e.target.value)}
                            className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        >
                            <option value="new">{t('apply.new_track_option')}</option>
                            {subtitleTracks.map((track) => (
                                <option key={track.id} value={track.id}>
                                    {track.name}
                                </option>
                            ))}
                        </select>
                    </div>

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('apply.existing_content_label')}
                        </span>
                        <div className="flex gap-4">
                            <label className="flex cursor-pointer items-center gap-2 text-sm text-gray-300">
                                <input
                                    type="radio"
                                    name="transcription-mode"
                                    checked={mode === 'replace'}
                                    onChange={() => setMode('replace')}
                                    className="h-4 w-4 accent-sky-500"
                                />
                                {t('apply.mode_replace')}
                            </label>
                            <label className="flex cursor-pointer items-center gap-2 text-sm text-gray-300">
                                <input
                                    type="radio"
                                    name="transcription-mode"
                                    checked={mode === 'append'}
                                    onChange={() => setMode('append')}
                                    className="h-4 w-4 accent-sky-500"
                                />
                                {t('apply.mode_append')}
                            </label>
                        </div>
                    </div>
                </div>

                <div className="mt-6 flex justify-end gap-3 border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={applying}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white disabled:opacity-40"
                    >
                        {t('apply.cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={submit}
                        disabled={applying}
                        className="flex items-center gap-2 rounded-md bg-sky-500 px-6 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:opacity-40"
                    >
                        {applying && <Loader2 size={14} className="animate-spin"/>}
                        {applying ? t('apply.creating') : t('apply.create')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
