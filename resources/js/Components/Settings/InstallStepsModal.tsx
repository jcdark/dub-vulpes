import Modal from '@/Components/Modal';
import type {InstallEngineEntry, InstallStatusPayload} from '@/Components/Settings/settingsEnginesTypes';
import {Check, Loader2, PackageOpen} from 'lucide-react';
import {useTranslation} from 'react-i18next';

/** Passo a passo da instalação automática (códigos do classifyLine do backend) —
 * os textos visíveis ficam em locales/<lang>/settings.json (settings.steps.*) */
const INSTALL_STEP_DEFS: Record<string, {code: string; key: string}[]> = {
    seed_vc: [
        {code: 'clone', key: 'settings.steps.seed_vc.clone'},
        {code: 'venv', key: 'settings.steps.seed_vc.venv'},
        {code: 'deps', key: 'settings.steps.seed_vc.deps'},
        {code: 'done', key: 'settings.steps.seed_vc.done'},
    ],
    fish_speech: [
        {code: 'clone', key: 'settings.steps.fish_speech.clone'},
        {code: 'venv', key: 'settings.steps.fish_speech.venv'},
        {code: 'deps', key: 'settings.steps.fish_speech.deps'},
        {code: 'weights_v1', key: 'settings.steps.fish_speech.weights_v1'},
        {code: 'weights_v2', key: 'settings.steps.fish_speech.weights_v2'},
        {code: 'done', key: 'settings.steps.fish_speech.done'},
    ],
    omnivoice: [
        {code: 'venv', key: 'settings.steps.omnivoice.venv'},
        {code: 'deps', key: 'settings.steps.omnivoice.deps'},
        {code: 'done', key: 'settings.steps.omnivoice.done'},
    ],
    // Drama-3: instalação MANUAL (botão no card) — mesmo modal, status em
    // arquivo próprio no backend
    drama3: [
        {code: 'bin', key: 'settings.steps.drama3.bin'},
        {code: 'cudart', key: 'settings.steps.drama3.cudart'},
        {code: 'gguf', key: 'settings.steps.drama3.gguf'},
        {code: 'config', key: 'settings.steps.drama3.config'},
        {code: 'done', key: 'settings.steps.drama3.done'},
    ],
    // YuE2 (módulo de músicas): o ComfyUI é VERIFICADO (nunca instalado pelo
    // app); os dois checkpoints vêm do Hugging Face
    yue2: [
        {code: 'comfyui', key: 'settings.steps.yue2.comfyui'},
        {code: 'checkpoint', key: 'settings.steps.yue2.checkpoint'},
        {code: 'encoder', key: 'settings.steps.yue2.encoder'},
        {code: 'done', key: 'settings.steps.yue2.done'},
    ],
};

/** Estado visual de um passo, dado o passo corrente do motor. */
function stepState(stepCode: string, entry: InstallEngineEntry): 'pending' | 'active' | 'done' {
    const defs = INSTALL_STEP_DEFS[entry.key] ?? [];
    const steps = defs.filter((step) => {
        if (step.code === 'weights_v1') return (entry.weights ?? []).includes('v1');
        if (step.code === 'weights_v2') return (entry.weights ?? []).includes('v2');
        return true;
    });
    const currentIndex = entry.step ? steps.findIndex((step) => step.code === entry.step) : -1;

    if (entry.state === 'done' || entry.state === 'skipped') return 'done';
    if (currentIndex < 0) return 'pending';

    const myIndex = steps.findIndex((step) => step.code === stepCode);
    if (myIndex < currentIndex) return 'done';
    if (myIndex === currentIndex) return 'active';

    return 'pending';
}

/**
 * Modal do progresso da instalação automática dos motores pendentes
 * (Seed-VC / Fish Speech / OmniVoice): por motor, o passo a passo com
 * estado (feito/atual/pendente) e o log corrente enquanto roda.
 */
export default function InstallStepsModal({install, onClose}: {install: InstallStatusPayload; onClose: () => void}) {
    const {t} = useTranslation();
    const running = install.status === 'running';
    const failed = install.status === 'failed';

    return (
        <Modal show onClose={onClose} maxWidth="lg" dark closeable={!running} style={{width: '36rem'}}>
            <div id="engines-install-modal" className="p-6">
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <PackageOpen size={20} className="text-emerald-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('settings.install.title')}</h2>
                </div>

                <p className="mt-4 text-sm text-gray-400">
                    {running
                        ? t('settings.install.running')
                        : failed
                            ? t('settings.install.failed')
                            : t('settings.install.done')}
                </p>

                <div className="mt-5 space-y-5">
                    {(install.engines ?? []).map((entry) => {
                        const defs = (INSTALL_STEP_DEFS[entry.key] ?? []).filter((step) => {
                            if (step.code === 'weights_v1') return (entry.weights ?? []).includes('v1');
                            if (step.code === 'weights_v2') return (entry.weights ?? []).includes('v2');
                            return true;
                        });

                        return (
                            <div
                                key={entry.key}
                                className={`rounded-xl border p-4 ${
                                    entry.state === 'error'
                                        ? 'border-red-500/30 bg-red-500/5'
                                        : entry.state === 'done'
                                            ? 'border-emerald-500/30 bg-emerald-500/5'
                                            : 'border-white/10 bg-gray-900/50'
                                }`}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="flex items-center gap-2 text-sm font-semibold text-white">
                                        {entry.state === 'running' && <Loader2 size={14} className="animate-spin text-sky-400"/>}
                                        {entry.state === 'done' && <Check size={14} className="text-emerald-400"/>}
                                        {entry.label}
                                        {entry.weights && entry.weights.length > 0 && (
                                            <span className="text-xs font-normal text-gray-500">
                                                ({entry.weights.map((weight) => t('settings.install.weights', {weight: weight.toUpperCase()})).join(' + ')})
                                            </span>
                                        )}
                                    </span>
                                    <span className={`text-xs font-medium ${
                                        entry.state === 'error' ? 'text-red-400'
                                            : entry.state === 'done' ? 'text-emerald-400'
                                                : entry.state === 'running' ? 'text-sky-400'
                                                    : 'text-gray-500'
                                    }`}>
                                        {entry.state === 'error' ? t('settings.install.state_failed')
                                            : entry.state === 'done' ? t('settings.install.state_done')
                                                : entry.state === 'running' ? t('settings.install.state_running')
                                                    : t('settings.install.state_queued')}
                                    </span>
                                </div>

                                <ol className="mt-3 space-y-2">
                                    {defs.map((step, index) => {
                                        const state = stepState(step.code, entry);
                                        return (
                                            <li key={step.code} className="flex items-start gap-2.5">
                                                <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[10px] font-semibold">
                                                    {state === 'done' ? (
                                                        <span className="flex h-5 w-5 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-400">
                                                            <Check size={11}/>
                                                        </span>
                                                    ) : state === 'active' ? (
                                                        <span className="flex h-5 w-5 items-center justify-center rounded-full bg-sky-500/15 text-sky-400">
                                                            <Loader2 size={11} className="animate-spin"/>
                                                        </span>
                                                    ) : (
                                                        <span className="flex h-5 w-5 items-center justify-center rounded-full border border-gray-700 text-gray-600">
                                                            {index + 1}
                                                        </span>
                                                    )}
                                                </span>
                                                <span className={`text-sm ${state === 'pending' ? 'text-gray-500' : 'text-gray-200'}`}>
                                                    {t(step.key)}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ol>

                                {entry.state === 'running' && entry.log && (
                                    <p className="mt-3 truncate rounded-md bg-gray-950/60 px-2.5 py-1.5 font-mono text-[11px] text-gray-500" title={entry.log}>
                                        {entry.log}
                                    </p>
                                )}
                                {entry.state === 'error' && (
                                    <p className="mt-3 text-xs text-red-400">
                                        {entry.error ?? t('settings.install.error_log')}
                                    </p>
                                )}
                            </div>
                        );
                    })}
                </div>

                <div className="mt-5 flex justify-end border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={running}
                        className="rounded-md bg-sky-500 px-5 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        {running ? t('settings.install.btn_running') : failed ? t('settings.install.btn_details') : t('settings.install.btn_finish')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
