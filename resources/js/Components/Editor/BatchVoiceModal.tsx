import Modal from '@/Components/Modal';
import { appAlert } from '@/Components/Dialog';
import EmotionTextarea from '@/Components/Editor/EmotionTextarea';
import type { EngineOption } from '@/Components/Editor/GenerateAudioModal';
import type { TrackData } from '@/Components/Editor/Timeline';
import type { EmotionData } from '@/Components/Editor/editorTypes';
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
    /** Modelos de geração Fish Audio (radios) e o modelo corrente do usuário. */
    fishModels?: {id: string; label: string}[];
    fishModel?: string;
    /** Escolha de modelo Fish: persiste o padrão por baixo, sem recarregar. */
    onModelChange?: (model: string) => void;
    /** Tags de emoção disponíveis (autocomplete da caixa de emoções do lote). */
    emotions?: EmotionData[];
    /**
     * Bloco selecionado na timeline: o lote começa NELE (regra do dono,
     * 20/11/2026); sem seleção (ou fora da fila), começa no primeiro.
     */
    selectedClip?: {clipId: number; trackId: number} | null;
    /**
     * Fechamento em qualquer fase. `ran` = o lote chegou a disparar gerações
     * (o pai deve recarregar os dados para mostrar os áudios novos).
     */
    onClose: (ran: boolean) => void;
}

const SPEED_STORAGE_KEY = 'fishdub.tts.speed';
const PITCH_STORAGE_KEY = 'fishdub.tts.pitch';
const EMOTIONS_STORAGE_KEY = 'fishdub.tts.emotions';

/** Faixa da prosódia: os mesmos limites do modal individual de Gerar Áudio. */
const SPEED_MIN = 0.5;
const SPEED_MAX = 2;
const PITCH_MIN = -12;
const PITCH_MAX = 12;

/** Número da memória do navegador, validado na faixa (lixo = fallback). */
const storedNumber = (key: string, min: number, max: number, fallback: number) => {
    const raw = window.localStorage.getItem(key);
    if (raw === null) return fallback;
    const value = Number(raw);

    return Number.isFinite(value) && value >= min && value <= max ? value : fallback;
};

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
    fishModels = [],
    fishModel = 's2.1-pro',
    onModelChange,
    emotions = [],
    selectedClip = null,
    onClose,
}: BatchVoiceModalProps) {
    const { t, i18n } = useTranslation('translation', { keyPrefix: 'batch_voice' });
    const [phase, setPhase] = useState<'setup' | 'running' | 'done'>('setup');
    const [engineId, setEngineId] = useState('');
    // Prosódia e modelo (só Fish Audio expõe): mesmos valores do modal
    // individual, lembrando a última configuração usada (20/11/2026)
    const [speed, setSpeed] = useState(1);
    const [pitch, setPitch] = useState(0);
    const [model, setModel] = useState<string | null>(fishModel);
    // Emoções (tags [happy] etc.) prependidas ao início de CADA frase do
    // lote — exclusivo do Fish Audio, lembrando a última configuração usada
    const [emotionsPrefix, setEmotionsPrefix] = useState('');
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
        setSpeed(storedNumber(SPEED_STORAGE_KEY, SPEED_MIN, SPEED_MAX, 1));
        setPitch(Math.round(storedNumber(PITCH_STORAGE_KEY, PITCH_MIN, PITCH_MAX, 0)));
        setModel(fishModel);
        setEmotionsPrefix(window.localStorage.getItem(EMOTIONS_STORAGE_KEY) ?? '');
        // Deliberado: estado de abertura capturado uma única vez
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show]);

    if (!show || !track) return null;

    // Ordena por start_time: a fila "do selecionado pra frente" é pela
    // posição na TIMELINE, não pela ordem do array (que vem embaralhada do
    // backend — ordem de id/inserção). Sem ordenar, o slice por índice do
    // array regenerava tudo ou o subconjunto errado (bug do 25/11/2026)
    const clips = track.clips
        .filter((c) => c.content && c.media_path)
        .sort((a, b) => a.start_time - b.start_time);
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

    /**
     * Fila do lote: clips gerados da faixa (cenário 1) ou blocos de legenda
     * do capítulo (cenário 2). Regra do dono (20/11/2026): começa no bloco
     * SELECIONADO na timeline e segue até o fim; sem seleção (ou seleção
     * fora da fila), começa no primeiro.
     */
    const buildQueue = () => {
        const baseQueue = hasGenerated
            ? clips.map((c) => ({ clipId: c.id, trackId: track.id, text: c.content ?? '' }))
            : subtitleItems;
        const startIndex = selectedClip
            ? baseQueue.findIndex((item) => item.clipId === selectedClip.clipId)
            : -1;

        return startIndex > 0 ? baseQueue.slice(startIndex) : baseQueue;
    };

    const runBatch = async () => {
        const queue = buildQueue();

        // Prosódia e modelo são exclusivos do Fish Audio (mesmo contrato do
        // modal individual): engines sem a UI ficam com os padrões do backend
        const isFish = engineId === 'fish';

        cancelledRef.current = false;
        ranRef.current = true;
        setTotal(queue.length);
        setCompleted(0);
        setFailedCount(0);
        setWaitingCurrent(false);
        setPhase('running');

        for (const item of queue) {
            if (cancelledRef.current) break;

            // Emoções do lote: tags [happy] etc. vão no INÍCIO de cada frase
            // (só Fish Audio) — o mesmo formato de tag do modal individual
            const prefix = isFish ? emotionsPrefix.trim() : '';
            const text = prefix ? `${prefix} ${item.text}` : item.text;

            const payload: Record<string, unknown> = hasGenerated
                // O STS da voz de referência é automático (estratégia do
                // usuário, tts_sts) — o job cuida depois do TTS
                ? { text, voice_id: track.voice_id, engine: engineId }
                // Cria o clip de áudio NOVO nesta faixa (alvo)
                : { text, voice_id: track.voice_id, target_track_id: track.id, engine: engineId };
            if (isFish) {
                payload.speed = speed;
                payload.pitch = pitch;
                payload.model = model;
            }

            try {
                const { data } = await axios.post(
                    hasGenerated
                        ? route('clips.regenerateAudio', [projectId, chapterId, track.id, item.clipId])
                        : route('clips.generateAudio', [projectId, chapterId, item.trackId, item.clipId]),
                    payload,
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

                {engineId === 'fish' && (
                    // Prosódia e modelo: exclusivos do Fish Audio, os mesmos
                    // controles do modal "Gerar Áudio" (regra do dono, 20/11/2026)
                    <div className="pt-2">
                        <span className="mb-2 block text-xs font-medium text-gray-400">
                            {t('prosody_label')}
                        </span>
                        <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                            <label className="flex items-center gap-2.5 text-sm text-gray-300">
                                <span className="w-20 shrink-0">{t('speed_label')}</span>
                                <input
                                    type="range"
                                    min={SPEED_MIN}
                                    max={SPEED_MAX}
                                    step={0.05}
                                    value={speed}
                                    onChange={(e) => {
                                        const value = Number(e.target.value);
                                        setSpeed(value);
                                        window.localStorage.setItem(SPEED_STORAGE_KEY, String(value));
                                    }}
                                    className="w-32 accent-sky-500"
                                />
                                <span className="w-14 shrink-0 text-right font-mono text-xs text-sky-300">
                                    {new Intl.NumberFormat(i18n.language, {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(speed)}×
                                </span>
                            </label>
                            <label className="flex items-center gap-2.5 text-sm text-gray-300">
                                <span className="w-20 shrink-0">{t('pitch_label')}</span>
                                <input
                                    type="range"
                                    min={PITCH_MIN}
                                    max={PITCH_MAX}
                                    step={1}
                                    value={pitch}
                                    onChange={(e) => {
                                        const value = Number(e.target.value);
                                        setPitch(value);
                                        window.localStorage.setItem(PITCH_STORAGE_KEY, String(value));
                                    }}
                                    className="w-32 accent-sky-500"
                                />
                                <span className="w-14 shrink-0 text-right font-mono text-xs text-sky-300">
                                    {pitch > 0 ? '+' : ''}{pitch} {t('pitch_unit')}
                                </span>
                            </label>
                        </div>

                        {fishModels.length > 0 && (
                            <div className="mt-3">
                                <span className="mb-2 block text-xs font-medium text-gray-400">
                                    {t('generation_model_label')}
                                </span>
                                <div className="flex flex-wrap gap-4">
                                    {fishModels.map((option) => (
                                        <label
                                            key={option.id}
                                            className="flex cursor-pointer items-center gap-2 text-sm text-gray-300 transition hover:text-white"
                                        >
                                            <input
                                                type="radio"
                                                name="batch-audio-model"
                                                value={option.id}
                                                checked={model === option.id}
                                                onChange={() => {
                                                    setModel(option.id);
                                                    // Escolha já persiste o padrão por
                                                    // baixo (setting do usuário)
                                                    onModelChange?.(option.id);
                                                }}
                                                className="h-4 w-4 accent-sky-500"
                                            />
                                            {option.label}
                                        </label>
                                    ))}
                                </div>
                            </div>
                        )}

                        {/* Emoções do lote (pedido do dono, 24/11/2026): tags
                        no início de CADA frase convertida. Digite "[" para o
                        autocomplete das emoções no idioma da interface */}
                        <div className="mt-3">
                            <label
                                htmlFor="batch-emotions"
                                className="mb-1 block text-xs font-medium text-gray-400"
                            >
                                {t('emotions_label')}
                            </label>
                            <EmotionTextarea
                                id="batch-emotions"
                                value={emotionsPrefix}
                                onChange={(value) => {
                                    setEmotionsPrefix(value);
                                    window.localStorage.setItem(EMOTIONS_STORAGE_KEY, value);
                                }}
                                emotions={emotions}
                                rows={2}
                                placeholder={t('emotions_placeholder')}
                            />
                            <p className="mt-1 text-xs leading-relaxed text-gray-500">
                                {t('emotions_hint')}
                            </p>
                        </div>
                    </div>
                )}

                <p className="text-xs leading-relaxed text-gray-500">
                    {hasGenerated ? t('hint') : t('hint_blocks')}
                </p>

                {(() => {
                    const first = buildQueue()[0];

                    return first ? (
                        <p className="text-xs text-sky-300/80">
                            {t('start_at', { text: first.text.length > 40 ? `${first.text.slice(0, 40)}…` : first.text })}
                        </p>
                    ) : null;
                })()}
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
