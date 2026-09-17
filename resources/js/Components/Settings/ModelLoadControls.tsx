import type {LocalStatusEntry} from '@/Components/Settings/settingsEnginesTypes';
import {Eject, HardDriveDownload, Loader2} from 'lucide-react';
import {useTranslation} from 'react-i18next';

interface ModelLoadControlsProps {
    engineId: string;
    entry?: LocalStatusEntry;
    busy: boolean;
    result?: {ok: boolean; message: string};
    onLoad: () => void;
    onEject: () => void;
}

/**
 * Botões de carga/ejeção do modelo (POST /models/switch e /models/eject).
 * Engines do registry ejeta o modelo da VRAM; servidores dedicados
 * (fish_speech_*) encerram o processo — o modelo é residente nele.
 */
export default function ModelLoadControls({engineId, entry, busy, result, onLoad, onEject}: ModelLoadControlsProps) {
    const {t} = useTranslation();

    const loading = entry?.status === 'loading' || busy;
    // 'down' traz roles apenas como dica de papel (allStatus inactive()) —
    // servidor/modelo fora do ar nunca está residente
    const resident = entry?.status !== 'down'
        && (entry?.status === 'ready' || (entry?.roles?.length ?? 0) > 0);

    let control: React.ReactNode = null;
    if (loading) {
        control = (
            <span className="inline-flex items-center gap-2 rounded-md border border-amber-500/30 px-4 py-2 text-sm text-amber-300">
                <Loader2 size={14} className="animate-spin"/>
                {t('settings.local.loading_model')}
            </span>
        );
    } else if (resident) {
        control = (
            <button
                type="button"
                onClick={onEject}
                className="inline-flex items-center gap-2 rounded-md border border-red-500/30 px-4 py-2 text-sm text-red-300 transition hover:bg-red-500/10"
            >
                <Eject size={14}/>
                {t('settings.local.eject_model')}
            </button>
        );
    } else {
        control = (
            <button
                type="button"
                onClick={onLoad}
                className="inline-flex items-center gap-2 rounded-md border border-emerald-500/30 px-4 py-2 text-sm text-emerald-300 transition hover:bg-emerald-500/10"
            >
                <HardDriveDownload size={14}/>
                {t('settings.local.load_model')}
            </button>
        );
    }

    return (
        <div className="space-y-2">
            {control && <div className="flex gap-2">{control}</div>}
            {result && (
                <div
                    className={`rounded-lg border px-3 py-2 text-sm ${
                        result.ok
                            ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                            : 'border-red-500/30 bg-red-500/10 text-red-300'
                    }`}
                >
                    {result.message}
                </div>
            )}
        </div>
    );
}
