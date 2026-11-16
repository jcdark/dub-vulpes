import {Check, Loader2, X} from 'lucide-react';
import {useEffect, useState} from 'react';
import axios from 'axios';
import {useTranslation} from 'react-i18next';
import {ReferenceVoiceOption} from '@/Components/Editor/ReferenceVoiceModal';
import {appAlert} from '@/Components/Dialog';

interface VoiceOption extends ReferenceVoiceOption {
    /** Duração atual do clipe da voz (s) — null sem clipe no disco. */
    duration: number | null;
}

interface Props {
    show: boolean;
    /** Clip cujo áudio será acrescentado à referência (janela do menu). */
    clipId: number | null;
    /** Voz de referência já vinculada à faixa — vem pré-selecionada. */
    currentReferenceId: number | null;
    onClose: () => void;
}

/**
 * "+ voz de referência (Existente)" (pedido do dono, 16/11/2026): escolhe
 * uma voz de referência existente (a da faixa vem pré-marcada) e acrescenta
 * o áudio do clip ao clipe dela até completar 60 s — estourou? o trecho
 * novo é cortado no backend. Mais material de fala = clonagem melhor.
 * Vozes que já atingiram os 60 s ficam desabilitadas com o selo do limite.
 */
export default function AppendReferenceModal({show, clipId, currentReferenceId, onClose}: Props) {
    const {t} = useTranslation();
    const [voices, setVoices] = useState<VoiceOption[]>([]);
    const [loading, setLoading] = useState(false);
    const [search, setSearch] = useState('');
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        if (!show) return;
        setSearch('');
        setLoading(true);
        axios
            .get(route('referenceVoices.all'))
            .then(({data}) => {
                const list = (data?.voices ?? []) as VoiceOption[];
                setVoices(list);
                // Pré-seleção: a voz da faixa, mas NÃO se ela já completou
                // os 60 s (não aceita mais material)
                const current = list.find((voice) => voice.id === currentReferenceId);
                setSelectedId(current && (current.duration ?? 0) < 60 ? current.id : null);
            })
            .catch(() => setVoices([]))
            .finally(() => setLoading(false));
    }, [show, currentReferenceId]);

    const normalizeText = (value: string) =>
        value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

    const filtered = voices.filter((voice) => normalizeText(voice.name).includes(normalizeText(search)));

    const submit = async () => {
        if (!clipId || selectedId === null || submitting) return;
        setSubmitting(true);
        try {
            const {data} = await axios.post(route('referenceVoices.appendReference', selectedId), {clip_id: clipId});
            await appAlert(data?.message ?? t('append_reference.done'), {success: true});
            onClose();
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message ?? error.response?.data?.errors?.audio?.[0]
                : undefined;
            await appAlert(message ?? t('append_reference.error'), {danger: true});
        } finally {
            setSubmitting(false);
        }
    };

    if (!show) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4">
            <div className="flex max-h-[80vh] w-[420px] flex-col overflow-hidden rounded-xl border border-white/10 bg-gray-900">
                <div className="flex items-center justify-between border-b border-white/10 px-5 py-4">
                    <h2 className="text-sm font-semibold text-white">{t('append_reference.title')}</h2>
                    <button type="button" onClick={onClose} className="rounded-full p-1 text-gray-400 transition hover:bg-white/10 hover:text-white">
                        <X size={16}/>
                    </button>
                </div>

                <div className="flex flex-col gap-3 overflow-y-auto p-5">
                    <p className="text-xs text-gray-400">
                        {t('append_reference.subtitle')}
                    </p>

                    {currentReferenceId !== null && (
                        <p className="rounded-md border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-xs text-emerald-300">
                            {t('append_reference.current_marked')}
                        </p>
                    )}

                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('append_reference.search')}
                        className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                    />

                    <div className="flex max-h-64 flex-col gap-1 overflow-y-auto">
                        {loading && (
                            <div className="flex items-center justify-center gap-2 py-6 text-sm text-gray-400">
                                <Loader2 size={16} className="animate-spin"/>
                                {t('append_reference.loading')}
                            </div>
                        )}
                        {!loading && filtered.length === 0 && (
                            <p className="py-6 text-center text-sm text-gray-500">
                                {t('append_reference.none_available')}
                            </p>
                        )}
                        {filtered.map((voice) => {
                            const complete = (voice.duration ?? 0) >= 60;
                            return (
                                <button
                                    key={voice.id}
                                    type="button"
                                    onClick={() => !complete && setSelectedId(voice.id)}
                                    disabled={complete}
                                    className={`flex items-center gap-3 rounded-md border px-3 py-2 text-left transition ${
                                        selectedId === voice.id
                                            ? 'border-sky-400/60 bg-sky-500/10'
                                            : 'border-white/10 bg-gray-900/50'
                                    } ${complete ? 'cursor-not-allowed opacity-45' : 'hover:border-sky-400/30'}`}
                                >
                                    {voice.avatar_url ? (
                                        <img src={voice.avatar_url} alt="" className="h-8 w-8 rounded-full object-cover"/>
                                    ) : (
                                        <span className="flex h-8 w-8 items-center justify-center rounded-full bg-gray-800 text-xs text-gray-400">
                                            {voice.name.slice(0, 1).toUpperCase()}
                                        </span>
                                    )}
                                    <span className="flex-1 truncate text-sm text-white">{voice.name}</span>
                                    {voice.duration !== null && !complete && (
                                        <span className="rounded-full bg-gray-800 px-2 py-0.5 text-[10px] text-gray-400">
                                            {Math.round(voice.duration)}s
                                        </span>
                                    )}
                                    {complete && (
                                        <span className="rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] text-amber-300">
                                            {t('append_reference.limit_reached')}
                                        </span>
                                    )}
                                    {voice.id === currentReferenceId && (
                                        <span className="rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] text-emerald-300">
                                            {t('append_reference.current_badge')}
                                        </span>
                                    )}
                                    {selectedId === voice.id && <Check size={14} className="text-sky-400"/>}
                                </button>
                            );
                        })}
                    </div>
                </div>

                <div className="flex justify-end gap-2 border-t border-white/10 px-5 py-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-md px-3 py-2 text-sm text-gray-400 transition hover:bg-white/5 hover:text-white"
                    >
                        {t('append_reference.cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={submit}
                        disabled={selectedId === null || submitting}
                        className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {submitting ? <Loader2 size={14} className="animate-spin"/> : <Check size={14}/>}
                        {t('append_reference.confirm')}
                    </button>
                </div>
            </div>
        </div>
    );
}
