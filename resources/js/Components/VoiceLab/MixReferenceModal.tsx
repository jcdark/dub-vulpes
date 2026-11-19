import {ArrowLeftRight, FlaskConical} from 'lucide-react';
import {useEffect, useState} from 'react';
import {useTranslation} from 'react-i18next';
import Modal from '@/Components/Modal';
import AvatarSelect from '@/Components/AvatarSelect';

export interface ReferenceVoiceMeta {
    id: number;
    name: string;
    language?: string | null;
    avatar_url?: string | null;
    audio_url?: string | null;
}

export interface MixSelection {
    voice_a_id: number;
    voice_b_id: number;
    /** Peso da voz A em % (a voz B fica com o resto). */
    ratio: number;
}

interface MixReferenceModalProps {
    open: boolean;
    voices: ReferenceVoiceMeta[];
    initial: MixSelection | null;
    onClose: () => void;
    onConfirm: (mix: MixSelection) => void;
}

/**
 * Mistura experimental de duas vozes de referência (voz A + voz B → timbre
 * "C"): o servidor concatena os áudios das duas vozes na proporção
 * escolhida e usa a referência composta na conversão — os encoders de
 * timbre derivam um embedding médio e o resultado soa como uma terceira
 * voz. A referência composta NUNCA entra na biblioteca (efêmera, como toda
 * a tela).
 */
export default function MixReferenceModal({open, voices, initial, onClose, onConfirm}: MixReferenceModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'voice_lab.mix_modal'});

    const [voiceA, setVoiceA] = useState<number | null>(null);
    const [voiceB, setVoiceB] = useState<number | null>(null);
    const [ratio, setRatio] = useState(50);

    useEffect(() => {
        if (!open) return;
        setVoiceA(initial?.voice_a_id ?? null);
        setVoiceB(initial?.voice_b_id ?? null);
        setRatio(initial?.ratio ?? 50);
    }, [open, initial]);

    const options = voices.map((voice) => ({value: voice.id, label: voice.name, avatarUrl: voice.avatar_url}));
    const valid = voiceA !== null && voiceB !== null && voiceA !== voiceB;

    const confirm = () => {
        if (!valid) return;
        onConfirm({voice_a_id: voiceA as number, voice_b_id: voiceB as number, ratio});
        onClose();
    };

    const swap = () => {
        setVoiceA(voiceB);
        setVoiceB(voiceA);
        setRatio(100 - ratio);
    };

    return (
        <Modal show={open} onClose={onClose} maxWidth="md" dark style={{width: '32rem'}}>
            <div className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <FlaskConical size={20} className="text-violet-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('title')}</h2>
                    <span className="rounded-full border border-violet-500/40 bg-violet-500/10 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-violet-300">
                        {t('badge')}
                    </span>
                </div>

                <p className="mt-3 text-sm text-gray-500">{t('subtitle')}</p>

                <div className="mt-4 space-y-3">
                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('voice_a')} <span className="text-sky-400">{ratio}%</span>
                        </span>
                        <AvatarSelect
                            id="voice-lab-mix-a"
                            value={voiceA ?? ''}
                            options={options}
                            onChange={(value) => setVoiceA(value === '' ? null : Number(value))}
                            emptyLabel={t('choose_a')}
                        />
                    </div>

                    <div className="flex items-center gap-3">
                        <input
                            type="range"
                            value={ratio}
                            min={5}
                            max={95}
                            step={5}
                            onChange={(e) => setRatio(Number(e.target.value))}
                            className="h-1.5 flex-1 cursor-pointer accent-violet-500"
                        />
                        <button
                            type="button"
                            onClick={swap}
                            className="flex shrink-0 items-center gap-1 rounded-md border border-white/10 px-2 py-1.5 text-[11px] text-gray-400 transition hover:bg-white/5 hover:text-white"
                            title={t('swap')}
                        >
                            <ArrowLeftRight size={12}/>
                            {t('swap')}
                        </button>
                    </div>

                    <div>
                        <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('voice_b')} <span className="text-emerald-400">{100 - ratio}%</span>
                        </span>
                        <AvatarSelect
                            id="voice-lab-mix-b"
                            value={voiceB ?? ''}
                            options={options}
                            onChange={(value) => setVoiceB(value === '' ? null : Number(value))}
                            emptyLabel={t('choose_b')}
                        />
                    </div>

                    {voiceA !== null && voiceB !== null && voiceA === voiceB && (
                        <p className="rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-300">
                            {t('same_voice_error')}
                        </p>
                    )}

                    <p className="rounded-md border border-violet-500/30 bg-violet-500/10 px-3 py-2 text-[11px] leading-snug text-violet-200/80">
                        {t('experimental_note')}
                    </p>
                </div>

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
                        onClick={confirm}
                        disabled={!valid}
                        className="rounded-md bg-violet-500 px-4 py-2 text-sm font-medium text-gray-950 transition hover:bg-violet-400 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        {t('confirm')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
