import Modal from '@/Components/Modal';
import {Check, Loader2, Mic} from 'lucide-react';
import {useTranslation} from 'react-i18next';

export interface GenerationStep {
    label: string;
    state: 'pending' | 'active' | 'done';
    /** Detalhe da etapa ativa (ex.: "carregando modelo local..."). */
    detail?: string | null;
}

interface GenerationStepsModalProps {
    show: boolean;
    steps: GenerationStep[];
    /** Com erro o modal libera o fechamento (e mostra o motivo). */
    error?: string | null;
    onErrorDismiss?: () => void;
}

/**
 * Passos da geração híbrida (TTS → STS) em modal BLOQUEANTE: sem botão de
 * fechar enquanto roda — a tela e as ações ficam travadas até o fim.
 */
export default function GenerationStepsModal({show, steps, error = null, onErrorDismiss}: GenerationStepsModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'generation_steps'});

    if (!show) return null;

    return (
        <Modal show={show} onClose={() => {}} maxWidth="md" dark closeable={false} style={{width: '30rem'}}>
            <div id="generation-steps-modal" className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <Mic size={20} className="text-sky-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('title')}</h2>
                </div>

                <p className="mt-3 text-sm text-gray-500">
                    {error
                        ? t('interrupted')
                        : t('wait_blocked')}
                </p>

                <ol className="mt-5 space-y-4">
                    {steps.map((step, index) => (
                        <li key={step.label} className="flex items-start gap-3">
                            <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full">
                                {step.state === 'done' ? (
                                    <span className="flex h-7 w-7 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-400">
                                        <Check size={14}/>
                                    </span>
                                ) : step.state === 'active' ? (
                                    <span className="flex h-7 w-7 items-center justify-center rounded-full bg-sky-500/15 text-sky-400">
                                        <Loader2 size={14} className="animate-spin"/>
                                    </span>
                                ) : (
                                    <span className={`flex h-7 w-7 items-center justify-center rounded-full border text-xs font-semibold ${
                                        error ? 'border-gray-700 text-gray-600' : 'border-gray-600 text-gray-500'
                                    }`}>
                                        {index + 1}
                                    </span>
                                )}
                            </span>
                            <span className="min-w-0 pt-1">
                                <span className={`block text-sm font-medium ${
                                    step.state === 'pending' ? 'text-gray-500' : 'text-white'
                                }`}>
                                    {step.label}
                                </span>
                                {step.state === 'active' && step.detail && (
                                    <span className="mt-0.5 block text-xs text-sky-300">{step.detail}</span>
                                )}
                            </span>
                        </li>
                    ))}
                </ol>

                {error && (
                    <>
                        <p className="mt-4 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
                            {error}
                        </p>
                        <div className="mt-4 flex justify-end">
                            <button
                                type="button"
                                onClick={onErrorDismiss}
                                className="rounded-md bg-gray-800 px-4 py-2 text-sm font-medium text-white transition hover:bg-gray-700"
                            >
                                {t('close')}
                            </button>
                        </div>
                    </>
                )}
            </div>
        </Modal>
    );
}
