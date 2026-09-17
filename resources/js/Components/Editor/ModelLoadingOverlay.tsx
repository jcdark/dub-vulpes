import {Loader2} from 'lucide-react';
import {useTranslation} from 'react-i18next';

/**
 * Overlay bloqueante de carregamento de modelo local (ai-runner).
 * label = nome amigável da engine (config engines.{id}.label).
 */
export default function ModelLoadingOverlay({label}: {label: string | null}) {
    const {t} = useTranslation('translation', {keyPrefix: 'model_loading'});

    if (!label) return null;

    return (
        <div
            id="model-loading-overlay"
            className="fixed inset-0 z-[100] flex flex-col items-center justify-center gap-4 bg-gray-950/90 backdrop-blur-sm"
        >
            <Loader2 size={40} className="animate-spin text-sky-400"/>
            <p className="text-lg font-medium text-white">
                {t('loading_model', {label})}
            </p>
            <p className="max-w-sm text-center text-xs text-gray-500">
                {t('first_load_hint')}
            </p>
        </div>
    );
}
