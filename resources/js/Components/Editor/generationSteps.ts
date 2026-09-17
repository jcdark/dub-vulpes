import type { GenerationStep } from '@/Components/Editor/GenerationStepsModal';

/**
 * Plano de etapas de uma geração (job calcula no servidor): cada etapa só
 * entra quando precisa — ejeção do motor residente, carga do novo modelo,
 * geração TTS e aplicação do STS. Compartilhado entre a tela TTS e o
 * editor para a mesma UX no modal de progresso.
 */
export interface PlanStep {
    key: 'eject' | 'load' | 'tts' | 'sts';
    /** Motor da etapa (carga/TTS/STS) */
    engine?: string;
    /** Motores a ejetar (etapa eject) */
    engines?: string[];
}

/** Estado do acompanhamento (polling do status da geração). */
export interface PlanProgress {
    steps: PlanStep[];
    stage: string | null;
    status: string;
    error: string | null;
}

type Translate = (key: string, options?: Record<string, unknown>) => string;

export const planStepLabel = (step: PlanStep, t: Translate): string => {
    switch (step.key) {
        case 'eject':
            return t('tts.step_eject', {engines: (step.engines ?? []).join(', ')});
        case 'load':
            return t('tts.step_load', {engine: step.engine ?? ''});
        case 'tts':
            return t('tts.step_tts', {engine: step.engine ?? ''});
        default:
            return t('tts.step_sts', {engine: step.engine ?? ''});
    }
};

/**
 * Mapeia o plano do servidor para as etapas do modal: passadas ficam
 * concluídas, a etapa corrente em spinner (com detalhe de carga) e as
 * demais pendentes. Sem plano ainda (job na fila) mostra "preparando".
 */
export const buildModalSteps = (progress: PlanProgress, t: Translate): GenerationStep[] => {
    const steps = progress.steps;
    const failed = progress.status === 'failed' || progress.error !== null;

    if (steps.length === 0) {
        return [{label: t('tts.step_prepare'), state: failed ? 'pending' : 'active'}];
    }

    const stageIndex = progress.stage !== null
        ? steps.findIndex((step) => step.key === progress.stage)
        : -1;

    return steps.map((step, index) => ({
        label: planStepLabel(step, t),
        state: (index < stageIndex
            ? 'done'
            : index === stageIndex ? 'active' : 'pending') as GenerationStep['state'],
        detail: index === stageIndex && !failed
            ? (step.key === 'load' && progress.status === 'loading'
                ? t('tts.step_load_detail')
                : step.key === 'sts' ? t('tts.step_sts_detail') : null)
            : null,
    }));
};
