import Modal from '@/Components/Modal';
import { appAlert } from '@/Components/Dialog';
import type { EngineOption } from '@/Components/Editor/GenerateAudioModal';
import type { TrackData } from '@/Components/Editor/Timeline';
import { startJobPolling } from '@/Components/Editor/useJobPolling';
import { ListMusic, Loader2 } from 'lucide-react';
import axios from 'axios';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

/** Bloco de legenda a gerar como áudio (faixa de áudio sem áudios gerados). */
export interface BatchSubtitleItem {
    clipId: number;
    trackId: number;
    text: string;
}

interface BatchVoiceModalProps {
    show: boolean;
    /** Faixa de áudio alvo: os clips gerados dela serão regerados. */
    track: TrackData | null;
    /** Nomes dos locutores por id de voz (para exibir o atribuído à faixa). */
    voiceNames: Record<number, string>;
    /** Blocos de legenda do capítulo — usados quando a faixa não tem áudio gerado. */
    subtitleItems: BatchSubtitleItem[];
    engines: EngineOption[];
    engineDefault: string;
    projectId: number;
    chapterId: number;
    /**
     * Fechamento em qualquer fase. `ran` = o lote chegou a disparar gerações
     * (o pai deve recarregar os dados para mostrar os áudios novos).
     */
    onClose: (ran: boolean) => void;
}

/**
 * "Gerar Voz em lote" (menu de contexto da faixa de áudio): regenera TODOS
 * os áudios já gerados da faixa com o locutor atribuído e a voz de
 * referência do STS (quando houver — estratégia do usuário), usando o motor
 * escolhido no select. Processamento em LISTA (um clip por vez); o progresso
 * mostra concluídos/total (2/15) e o Cancelar interrompe mantendo o que já
 * foi convertido — os clips ainda por gerar ficam como estavam.
 */
export default function BatchVoiceModal({
    show,
    track,
    voiceNames,
    subtitleItems,
    engines,
    engineDefault,
    projectId,
    chapterId,
    onClose,
}: BatchVoiceModalProps) {
    const { t } = useTranslation('translation', { keyPrefix: 'batch_voice' });
    const [phase, setPhase] = useState<'setup' | 'running' | 'done'>('setup');
    const [engineId, setEngineId] = useState('');
    const [total, setTotal] = useState(0);
    const [completed, setCompleted] = useState(0);
    const [failedCount, setFailedCount] = useState(0);
    const [fatalError, setFatalError] = useState<string | null>(null);
    const [waitingCurrent, setWaitingCurrent] = useState(false);

    // Controles do loop assíncrono: refs porque o cancelamento e o
    // destravamento da Promise vêm de handlers fora do ciclo do loop
    const cancelledRef = useRef(false);
    const ranRef = useRef(false);
    const activePollRef = useRef<{ stop: () => void } | null>(null);
    const resolveCurrentRef = useRef<((ok: boolean) => void) | null>(null);

    // Reset SOMENTE na transição fechado → aberto (padrão dos modais do
    // editor: mudanças de props com o modal aberto não mexem no estado)
    const wasOpen = useRef(false);
    useEffect(() => {
        if (!show) {
            wasOpen.current = false;
            return;
        }
        if (wasOpen.current) return;
        wasOpen.current = true;

        setPhase('setup');
        setFatalError(null);
        setFailedCount(0);
        setCompleted(0);
        setTotal(0);
        setWaitingCurrent(false);
        cancelledRef.current = false;
        ranRef.current = false;
        activePollRef.current = null;
        resolveCurrentRef.current = null;

        const initial = [engineDefault].find((id) => engines.some((e) => e.id === id))
            ?? engines[0]?.id
            ?? '';
        setEngineId(initial);
        // Deliberado: estado de abertura capturado uma única vez
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show]);

    if (!show || !track) return null;

    const clips = track.clips.filter((c) => c.content && c.media_path);
    const engine = engines.find((e) => e.id === engineId) ?? null;
    // voiceNames é trackId → nome (mapa do Editor), não voiceId → nome
    const voiceName = track.voice_id !== null
        ? voiceNames[track.id] ?? null
        : null;
    // Regra do dono (15/11/2026): com áudio gerado, regenera cada um com o
    // texto atual; sem NENHUM áudio gerado, gera cada bloco da legenda como
    // áudio nesta faixa, um a um
    const hasGenerated = clips.length > 0;

    /**
     * Espera o job da geração terminar (ready → true / failed → false).
     * O Cancelar destrava a Promise via resolveCurrentRef — o job continua
     * no servidor e o áudio aparece no reload final.
     */
    const waitForGeneration = (generationId: number): Promise<boolean> =>
        new Promise((resolve) => {
            resolveCurrentRef.current = resolve;
            const finish = (ok: boolean) => {
                activePollRef.current = null;
                resolveCurrentRef.current = null;
                resolve(ok);
            };
            const poller = startJobPolling<{status: string; error?: string | null}>({
                statusUrlFor: (id) => route('clips.generateAudio.status', id),
                intervalMs: 2000,
                maxFailures: 3,
                // Prazo por clip: o mesmo do modal individual (config geração)
                maxDurationMs: 15 * 60 * 1000,
                authLostOn401: true,
                onAuthLost: () => window.location.reload(),
                onStatus: (data, api) => {
                    if (data.status === 'ready') {
                        api.stop();
                        finish(true);
                    } else if (data.status === 'failed') {
                        api.stop();
                        finish(false);
                    }
                },
                onGiveUp: () => finish(false),
            });
            activePollRef.current = poller;
            poller.begin(generationId);
        });

    const runBatch = async () => {
        // Fila fixada no início: cenário 1 = clips gerados da faixa;
        // cenário 2 = blocos de legenda do capítulo (gera como áudio aqui)
        const queue = hasGenerated
            ? clips.map((c) => ({ clipId: c.id, trackId: track.id, text: c.content ?? '' }))
            : subtitleItems;

        cancelledRef.current = false;
        ranRef.current = true;
        setTotal(queue.length);
        setCompleted(0);
        setFailedCount(0);
        setWaitingCurrent(false);
        setPhase('running');

        for (const item of queue) {
            if (cancelledRef.current) break;

            try {
                const { data } = hasGenerated
                    ? await axios.post(
                        route('clips.regenerateAudio', [projectId, chapterId, track.id, item.clipId]),
                        // O STS da voz de referência é automático (estratégia do
                        // usuário, tts_sts) — o job cuida depois do TTS
                        { text: item.text, voice_id: track.voice_id, engine: engineId },
                        { headers: { Accept: 'application/json' } },
                    )
                    : await axios.post(
                        route('clips.generateAudio', [projectId, chapterId, item.trackId, item.clipId]),
                        // Cria o clip de áudio NOVO nesta faixa (alvo)
                        { text: item.text, voice_id: track.voice_id, target_track_id: track.id, engine: engineId },
                        { headers: { Accept: 'application/json' } },
                    );
                setWaitingCurrent(true);
                const ok = await waitForGeneration(data.generation);
                setWaitingCurrent(false);
                if (cancelledRef.current) break;
                if (ok) {
                    setCompleted((c) => c + 1);
                } else {
                    setFailedCount((f) => f + 1);
                }
            } catch (error) {
                setWaitingCurrent(false);
                if (cancelledRef.current) break;

                // Falha ao DISPARAR (engine indisponível, servidor local fora):
                // todos os próximos falharia igual — interrompe o lote
                const message = axios.isAxiosError(error)
                    ? error.response?.data?.message ?? t('start_failed')
                    : t('start_failed');
                setFatalError(message);
                void appAlert(message, { danger: true });
                break;
            }
        }

        setWaitingCurrent(false);
        setPhase('done');
    };

    const cancelBatch = () => {
        cancelledRef.current = true;
        activePollRef.current?.stop();
        // Destrava o await do clip em curso (o job dele segue no servidor)
        resolveCurrentRef.current?.(false);
        setPhase('done');
    };

    const close = () => onClose(ranRef.current);

    // ---- Render das fases ----

    const setupView = (
        <>
            <div className="space-y-3 text-sm text-gray-300">
                <p className="flex items-center justify-between gap-3">
                    <span className="text-gray-400">{t('track_label')}</span>
                    <span className="font-medium text-white">{track.name}</span>
                </p>
                <p className="flex items-center justify-between gap-3">
                    <span className="text-gray-400">{hasGenerated ? t('clips_label') : t('blocks_label')}</span>
                    <span className="font-medium tabular-nums text-white">
                        {t('clips_value', { count: hasGenerated ? clips.length : subtitleItems.length })}
                    </span>
                </p>
                <p className="flex items-center justify-between gap-3">
                    <span className="text-gray-400">{t('speaker_label')}</span>
                    {voiceName ? (
                        <span className="font-medium text-white">{voiceName}</span>
                    ) : (
                        <span className="text-amber-300">{t('no_speaker')}</span>
                    )}
                </p>
                {track.reference_voice && (
                    <p className="flex items-center justify-between gap-3">
                        <span className="text-gray-400">{t('reference_label')}</span>
                        <span className="font-medium text-white">{track.reference_voice.name}</span>
                    </p>
                )}

                <div className="pt-1">
                    <label className="mb-1 block text-xs font-medium text-gray-400">
                        {t('engine_label')}
                    </label>
                    <select
                        value={engineId}
                        onChange={(e) => setEngineId(e.target.value)}
                        className="w-full rounded-md border border-white/10 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                    >
                        <optgroup label={t('engine_group_local')}>
                            {engines.filter((e) => e.kind === 'local').map((e) => (
                                <option key={e.id} value={e.id}>
                                    {e.label}{e.loaded ? ' ✓' : ''}
                                </option>
                            ))}
                        </optgroup>
                        <optgroup label={t('engine_group_cloud')}>
                            {engines.filter((e) => e.kind !== 'local').map((e) => (
                                <option key={e.id} value={e.id}>{e.label}</option>
                            ))}
                        </optgroup>
                    </select>
                    {engine && (
                        <p className="mt-1.5 text-xs text-gray-500">
                            {engine.kind === 'local'
                                ? engine.loaded
                                    ? t('engine_loaded')
                                    : t('engine_not_loaded')
                                : t('engine_cloud')}
                        </p>
                    )}
                </div>

                <p className="text-xs leading-relaxed text-gray-500">
                    {hasGenerated ? t('hint') : t('hint_blocks')}
                </p>
            </div>

            <div className="mt-6 flex justify-end gap-3 border-t border-white/10 pt-4">
                <button
                    type="button"
                    onClick={() => onClose(false)}
                    className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                >
                    {t('cancel')}
                </button>
                <button
                    type="button"
                    disabled={(hasGenerated ? clips.length : subtitleItems.length) === 0 || !track.voice_id || !engineId}
                    onClick={() => void runBatch()}
                    className="rounded-md bg-sky-500 px-5 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                    title={
                        (hasGenerated ? clips.length : subtitleItems.length) === 0
                            ? t('no_clips_title')
                            : !track.voice_id
                                ? t('no_speaker')
                                : undefined
                    }
                >
                    {t('generate')}
                </button>
            </div>
        </>
    );

    const progress = total > 0 ? Math.round((completed / total) * 100) : 0;

    const runningView = (
        <>
            <div className="flex flex-col items-center gap-1 py-2 text-center">
                <Loader2 size={22} className="animate-spin text-sky-400" />
                <p className="text-3xl font-bold tabular-nums text-white">
                    {completed}/{total}
                </p>
                <p className="text-sm text-gray-400">
                    {t('running_message', { engine: engine?.label ?? '' })}
                </p>
                {waitingCurrent && (
                    <p className="text-xs text-gray-500">{t('waiting_current')}</p>
                )}
            </div>

            {/* Barra de progresso */}
            <div className="mt-4 h-2.5 w-full overflow-hidden rounded-full bg-gray-700">
                <div
                    className="h-full rounded-full bg-sky-500 transition-all duration-300"
                    style={{ width: `${progress}%` }}
                />
            </div>
            <p className="mt-1 text-right text-xs tabular-nums text-gray-500">{progress}%</p>

            {failedCount > 0 && (
                <p className="mt-2 text-center text-xs text-amber-300">
                    {t('failed_count', { count: failedCount })}
                </p>
            )}

            <div className="mt-6 flex justify-end border-t border-white/10 pt-4">
                <button
                    type="button"
                    onClick={cancelBatch}
                    className="rounded-md border border-red-500/40 px-4 py-2 text-sm font-medium text-red-300 transition hover:bg-red-500/10"
                >
                    {t('cancel_batch')}
                </button>
            </div>
        </>
    );

    const doneView = (
        <>
            <div className="flex flex-col items-center gap-1 py-2 text-center">
                <ListMusic size={22} className={fatalError ? 'text-amber-300' : 'text-emerald-400'} />
                <p className="text-3xl font-bold tabular-nums text-white">
                    {completed}/{total}
                </p>
                <p className="text-sm text-gray-400">
                    {cancelledRef.current ? t('cancelled_message') : t('done_message')}
                </p>
            </div>

            {failedCount > 0 && (
                <p className="mt-2 text-center text-xs text-amber-300">
                    {t('failed_count', { count: failedCount })}
                </p>
            )}
            {fatalError && (
                <p className="mt-2 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-300">
                    {fatalError}
                </p>
            )}

            <div className="mt-6 flex justify-end border-t border-white/10 pt-4">
                <button
                    type="button"
                    onClick={close}
                    className="rounded-md bg-sky-500 px-5 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400"
                >
                    {t('close')}
                </button>
            </div>
        </>
    );

    return (
        <Modal show={show} onClose={close} maxWidth="md" dark>
            <div className="p-6">
                <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                    <ListMusic size={20} className="text-sky-400" />
                    {t('title')}
                </h2>
                <div className="mt-4">
                    {phase === 'setup' && setupView}
                    {phase === 'running' && runningView}
                    {phase === 'done' && doneView}
                </div>
            </div>
        </Modal>
    );
}
