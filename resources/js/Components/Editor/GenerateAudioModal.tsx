import Modal from '@/Components/Modal';
import EmotionTextarea from '@/Components/Editor/EmotionTextarea';
import type {EmotionData} from '@/Components/Editor/editorTypes';
import {appAlert} from '@/Components/Dialog';
import {Cloud, HardDrive, Mic, Search} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import axios from 'axios';
import {useTranslation} from 'react-i18next';
import type {LocalVoiceEntry} from '@/Pages/Voices/Index';

export interface SpeakerOption {
    trackId: number;
    trackName: string;
    voiceId: number;
    voiceName: string;
    avatarUrl: string | null;
    /** Engines em que a voz está disponível (binding pronto). */
    engines?: string[];
}

export interface EngineOption {
    id: string;
    label: string;
    /** 'cloud' | 'local' */
    kind: string;
    configured: boolean;
    /**
     * Motor pronto para uso agora: modelo local CARREGADO (status ready) ou
     * nuvem com chave configurada — alimenta o círculo verde/cinza.
     */
    loaded?: boolean;
}

interface GenerateAudioModalProps {
    show: boolean;
    initialText: string;
    speakers: SpeakerOption[];
    emotions: EmotionData[];
    engines: EngineOption[];
    engineDefault: string;
    /** 'tts' | 'tts_sts' — estratégia do usuário (T5). */
    generationStrategy?: string;
    /** Todas as vozes do usuário (com capabilities) — seção "Outras vozes". */
    voices?: LocalVoiceEntry[];
    /**
     * Faixa de áudio usada quando nenhuma track tem voz compatível com o
     * motor (o áudio precisa de uma faixa para aterrissar).
     */
    fallbackTrackId?: number | null;
    /** Modelos de geração Fish Audio (radios) e o modelo corrente do usuário. */
    fishModels?: {id: string; label: string}[];
    fishModel?: string;
    /** Escolha de modelo Fish: persiste o padrão por baixo, sem recarregar. */
    onModelChange?: (model: string) => void;
    /**
     * Locutor já marcado na abertura (regra do dono): edição de áudio → a
     * faixa/voz do próprio clip; criação → a voz da faixa de áudio alvo.
     */
    initialSpeakerTrackId?: number | null;
    initialSpeakerVoiceId?: number | null;
    onClose: () => void;
    /**
     * Prosódia da fala (velocidade × tom) — exclusiva do Fish Audio;
     * null = engine sem prosódia (padrões do backend).
     */
    onGenerate: (text: string, voiceId: number, targetTrackId: number, prosody: {speed: number; pitch: number} | null, engine: string, model?: string | null) => void;
    processing: boolean;
}

const ENGINE_STORAGE_KEY = 'fishdub.tts.engine';
// Prosódia lembra a última configuração usada (regra do dono, 20/11/2026),
// no mesmo espírito do motor de voz lembrado por ENGINE_STORAGE_KEY
const SPEED_STORAGE_KEY = 'fishdub.tts.speed';
const PITCH_STORAGE_KEY = 'fishdub.tts.pitch';

/** Faixa da prosódia: velocidade segue o range do prosody da API Fish. */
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

/** Busca de voz: sem acentos e minúsculas — "maria" acha "Maria Tavares". */
const normalizeText = (value: string) =>
    value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

export default function GenerateAudioModal({
                                               show,
                                               initialText,
                                               speakers,
                                               emotions,
                                               engines,
                                               engineDefault,
                                               generationStrategy = 'tts',
                                               voices = [],
                                               fallbackTrackId = null,
                                               fishModels = [],
                                               fishModel = 's2.1-pro',
                                               onModelChange,
                                               initialSpeakerTrackId = null,
                                               initialSpeakerVoiceId = null,
                                               onClose,
                                               onGenerate,
                                               processing,
                                           }: GenerateAudioModalProps) {
    const {t, i18n} = useTranslation('translation', {keyPrefix: 'generate_audio'});
    const [text, setText] = useState(initialText);
    const [selectedTrackId, setSelectedTrackId] = useState<number | null>(null);
    const [selectedOtherVoiceId, setSelectedOtherVoiceId] = useState<number | null>(null);
    const [voiceQuery, setVoiceQuery] = useState('');
    // Prosódia (Fish Audio): velocidade (0.5–2.0) e tom em semitons (−12..+12)
    const [speed, setSpeed] = useState(1);
    const [pitch, setPitch] = useState(0);
    // Modelo de geração Fish Audio (radios da row do estilo); outras
    // engines não enviam — null = modelo das configurações do usuário
    const [model, setModel] = useState<string | null>(fishModel);
    const [engineId, setEngineId] = useState<string>('');
    const [configuredEngines, setConfiguredEngines] = useState<Record<string, boolean>>({});
    const [apiKey, setApiKey] = useState('');
    const [connecting, setConnecting] = useState(false);
    const [connectError, setConnectError] = useState<string | null>(null);
    const [voiceStates, setVoiceStates] = useState<Record<number, LocalVoiceEntry>>({});

    // Reset das seleções SOMENTE na transição fechado → aberto. Se este
    // effect dependesse das props (engines/voices), qualquer re-render do
    // pai com nova identidade de array zeraria a voz/engine/texto que o
    // usuário acabou de escolher (ex.: fim do polling de geração).
    const wasOpen = useRef(false);
    useEffect(() => {
        if (!show) {
            wasOpen.current = false;
            return;
        }
        if (wasOpen.current) return;
        wasOpen.current = true;

        setText(initialText);
        setVoiceQuery('');
        setSpeed(storedNumber(SPEED_STORAGE_KEY, SPEED_MIN, SPEED_MAX, 1));
        setPitch(Math.round(storedNumber(PITCH_STORAGE_KEY, PITCH_MIN, PITCH_MAX, 0)));
        setApiKey('');
        setConnectError(null);
        setModel(fishModel);

        const stored = window.localStorage.getItem(ENGINE_STORAGE_KEY);
        const initial =
            [stored, engineDefault].find((id) => id && engines.some((e) => e.id === id))
            ?? engines[0]?.id
            ?? '';
        setEngineId(initial);
        setConfiguredEngines(Object.fromEntries(engines.map((e) => [e.id, e.configured])));
        setVoiceStates(Object.fromEntries(voices.map((v) => [v.id, v])));

        // Locutor já marcado na abertura (regra do dono): edição de áudio →
        // a faixa/voz do próprio clip; criação a partir da legenda → a voz
        // da faixa de áudio alvo. Voz incompatível com a engine inicial não
        // marca (o changeEngine também limparia)
        const preferred =
            speakers.find((s) => s.trackId === initialSpeakerTrackId)
            ?? speakers.find((s) => s.voiceId === initialSpeakerVoiceId)
            ?? speakers.find((s) => s.trackId === fallbackTrackId)
            ?? speakers[0]
            ?? null;
        if (preferred && (preferred.engines ?? []).includes(initial)) {
            setSelectedTrackId(preferred.trackId);
            setSelectedOtherVoiceId(null);
            return;
        }
        setSelectedTrackId(null);
        // Sem locutor de faixa compatível: a voz do clip entra como
        // "Outra voz" (ex.: clip gerado com voz que não está mais na track)
        const clipVoice =
            initialSpeakerVoiceId !== null
                ? voices.find((v) => v.id === initialSpeakerVoiceId)
                : null;
        if (clipVoice && voiceEngines(clipVoice).includes(initial)) {
            setSelectedOtherVoiceId(clipVoice.id);
            return;
        }
        setSelectedOtherVoiceId(null);

        // Deliberado: valores de abertura capturados no momento em que o
        // modal abre; mudanças de props com o modal aberto NÃO resetam estado
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [show]);

    const voiceOf = (id: number): LocalVoiceEntry | undefined =>
        voiceStates[id] ?? voices.find((v) => v.id === id);

    const engine = engines.find((e) => e.id === engineId) ?? null;
    const engineConfigured = engine ? (configuredEngines[engine.id] ?? engine.configured) : false;
    const needsConnection = engine !== null && engine.kind === 'cloud' && !engineConfigured;
    // Valores no idioma da UI (ex.: "1,25" em pt-BR)
    const speedFormatter = new Intl.NumberFormat(i18n.language, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

    const changeEngine = (id: string) => {
        setEngineId(id);
        setApiKey('');
        setConnectError(null);
        window.localStorage.setItem(ENGINE_STORAGE_KEY, id);

        // Vozes indisponíveis para a engine ficam OCULTAS: limpa seleções
        // que não existem mais na lista filtrada
        setSelectedTrackId((current) => {
            const speaker = speakers.find((s) => s.trackId === current);

            return speaker && (speaker.engines ?? []).includes(id) ? current : null;
        });
        setSelectedOtherVoiceId((current) => {
            if (current === null) return null;
            const voice = voiceOf(current);

            return voice && voiceEngines(voice).includes(id) ? current : null;
        });
    };

    /** Conecta a engine (chave de API) — endpoint devolve JSON {ok, message}. */
    const connectEngine = async () => {
        if (!engine) return;
        if (apiKey.trim().length < 20) {
            setConnectError(t('api_key_min_length'));
            return;
        }

        setConnecting(true);
        setConnectError(null);

        try {
            const {data} = await axios.post(
                route('settings.engines.credentials.store', {engine: engine.id}),
                {api_key: apiKey.trim()},
            );

            if (data.ok) {
                setConfiguredEngines((prev) => ({...prev, [engine.id]: true}));
                setApiKey('');
            } else {
                setConnectError(String(data.message ?? t('invalid_key')));
            }
        } catch (error) {
            const response = (error as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            setConnectError(response?.errors?.api_key?.[0] ?? response?.message ?? t('key_validation_failed'));
        } finally {
            setConnecting(false);
        }
    };

    const selectedSpeaker = speakers.find((s) => s.trackId === selectedTrackId) ?? null;
    const selectedOtherVoice = selectedOtherVoiceId !== null ? voiceOf(selectedOtherVoiceId) ?? null : null;
    const otherVoices = voices.filter((v) => !speakers.some((s) => s.voiceId === v.id));

    const voiceEngines = (voice: LocalVoiceEntry): string[] =>
        voice.engines ?? (voice.capabilities.fish ? ['fish'] : []);

    // Voz indisponível para a engine selecionada não é anotada — é ocultada
    const availableSpeakers = engine === null
        ? speakers
        : speakers.filter((s) => (s.engines ?? []).includes(engine.id));
    const availableOtherVoices = engine === null
        ? otherVoices
        : otherVoices.filter((v) => voiceEngines(v).includes(engine.id));

    // Regra do projeto: todo seletor de voz filtra pelo nome digitado
    // (sem acento/caixa) — vale para locutores e para "Outras vozes"
    const voiceNeedle = normalizeText(voiceQuery).trim();
    const nameMatches = (name: string) =>
        voiceNeedle === '' || normalizeText(name).includes(voiceNeedle);
    const searchActive = voiceNeedle !== '';
    const shownSpeakers = availableSpeakers.filter((s) =>
        nameMatches(s.voiceName) || nameMatches(s.trackName));
    const shownOtherVoices = availableOtherVoices.filter((v) => nameMatches(v.name));

    /** Estratégia tts_sts: voz sem referência sai só-TTS (aviso no card). */
    const stsWarningFor = (voiceId: number): string | null => {
        if (generationStrategy !== 'tts_sts') return null;
        const voice = voiceOf(voiceId);
        return voice && !voice.capabilities.sts ? t('sts_unavailable') : null;
    };

    const submit = async () => {
        if (!engine || !text.trim() || processing || needsConnection) return;

        const voiceId = selectedSpeaker?.voiceId ?? selectedOtherVoice?.id;
        if (voiceId === undefined) return;

        // Sem track com voz compatível (ex.: motor local e as faixas usam
        // vozes só-nuvem): o áudio aterrissa na faixa de fallback
        const targetTrackId = selectedSpeaker?.trackId ?? availableSpeakers[0]?.trackId ?? fallbackTrackId;
        if (targetTrackId === undefined || targetTrackId === null) {
            await appAlert(t('no_audio_track'));
            return;
        }

        // Prosódia e modelo de geração são exclusivos do Fish Audio: sem a
        // UI para as outras engines, o backend fica com os padrões
        const isFish = engine.id === 'fish';
        onGenerate(
            text.trim(),
            voiceId,
            targetTrackId,
            isFish ? {speed, pitch} : null,
            engine.id,
            isFish ? model : null,
        );
    };

    return (
        <Modal
            show={show}
            onClose={onClose}
            maxWidth="full"
            dark
            style={{width: '70vw', maxWidth: '70vw'}}
        >
            <div
                id="generate-audio-modal"
                className="p-6"
                style={{height: '70vh', display: 'flex', flexDirection: 'column', overflow: 'hidden'}}
            >
                <div className="flex items-center gap-2 border-b border-white/10 pb-4">
                    <Mic size={20} className="text-sky-400"/>
                    <h2 className="text-lg font-semibold text-white">{t('title')}</h2>
                </div>

                <div className="mt-4 min-h-0 flex-1 overflow-y-auto pr-1">
                    <label
                        htmlFor="generate-audio-text"
                        className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500"
                    >
                        {t('caption_text_label')}
                    </label>
                    <EmotionTextarea
                        id="generate-audio-text"
                        value={text}
                        onChange={setText}
                        emotions={emotions}
                        rows={3}
                        autoFocus
                        onKeyDown={(e) => {
                            // Shift+Enter gera o áudio (mesmo efeito do botão)
                            if (e.key === 'Enter' && e.shiftKey) {
                                e.preventDefault();
                                void submit();
                            }
                        }}
                    />

                    {engines.length > 0 && (
                        <div className="mt-5">
                            <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('engine_label')}
                            </span>
                            <div id="generate-audio-engines" className="flex flex-wrap gap-3">
                                {engines.map((option) => {
                                    const selected = engineId === option.id;
                                    const configured = configuredEngines[option.id] ?? option.configured;
                                    // Verde = pronto agora: modelo local CARREGADO
                                    // ou nuvem com chave; cinza = o resto
                                    const loaded = option.loaded
                                        ?? (option.kind === 'local' ? false : configured);
                                    return (
                                        <button
                                            key={option.id}
                                            type="button"
                                            onClick={() => changeEngine(option.id)}
                                            className={`flex items-center gap-2 rounded-xl border px-3 py-2 text-left text-sm transition ${
                                                selected
                                                    ? 'border-sky-400 bg-sky-500/10 ring-2 ring-sky-400 text-white'
                                                    : 'border-transparent bg-gray-900/50 text-gray-300 hover:border-white/10 hover:bg-white/5'
                                            }`}
                                        >
                                            {option.kind === 'local'
                                                ? <HardDrive size={14} className="text-emerald-400"/>
                                                : <Cloud size={14} className="text-sky-400"/>}
                                            <span className="font-medium">{option.label}</span>
                                            <span
                                                className={`ml-1 inline-flex h-2 w-2 rounded-full ${loaded ? 'bg-emerald-400' : 'bg-gray-600'}`}
                                                title={loaded
                                                    ? t('engine_loaded')
                                                    : option.kind === 'local'
                                                        ? t('engine_not_loaded')
                                                        : t('engine_needs_config')}
                                            />
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    {needsConnection && engine && (
                        <div
                            id="generate-audio-connect"
                            className="mt-3 rounded-xl border border-amber-500/30 bg-amber-500/5 p-4"
                        >
                            <span className="mb-2 block text-sm font-medium text-amber-200">
                                {t('connect_engine', {engine: engine.label})}
                            </span>
                            <span className="mb-2 block text-xs text-gray-500">
                                {t('connect_hint')}
                            </span>
                            <div className="flex gap-2">
                                <input
                                    type="password"
                                    value={apiKey}
                                    onChange={(e) => setApiKey(e.target.value)}
                                    placeholder={t('api_key_placeholder')}
                                    className="flex-1 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                                />
                                <button
                                    type="button"
                                    onClick={connectEngine}
                                    disabled={connecting}
                                    className="rounded-md bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-amber-400 disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {connecting ? t('validating') : t('save_and_validate')}
                                </button>
                            </div>
                            {connectError && <p className="mt-2 text-xs text-red-400">{connectError}</p>}
                        </div>
                    )}

                    {engineId === 'fish' && (
                        // Regra do dono (05/11/2026): prosódia e modelo de
                        // geração são exclusivos do Fish Audio, na mesma row.
                        // Estilos de fala saíram em 19/11/2026 — sem uso; no
                        // lugar, velocidade (prosody da API) e tom (semitons)
                        <div className="mt-5 flex flex-wrap items-start gap-10">
                            <div>
                                <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                    {t('prosody_label')}
                                </span>
                                <div id="generate-audio-prosody" className="flex flex-wrap items-center gap-x-8 gap-y-3">
                                    <label className="flex items-center gap-3 text-sm text-gray-300">
                                        <span className="w-20 shrink-0">{t('speed_label')}</span>
                                        <input
                                            id="generate-audio-speed"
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
                                            className="w-40 accent-sky-500"
                                        />
                                        <span className="w-16 shrink-0 text-right font-mono text-xs text-sky-300">
                                            {speedFormatter.format(speed)}×
                                        </span>
                                    </label>
                                    <label className="flex items-center gap-3 text-sm text-gray-300">
                                        <span className="w-20 shrink-0">{t('pitch_label')}</span>
                                        <input
                                            id="generate-audio-pitch"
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
                                            className="w-40 accent-sky-500"
                                        />
                                        <span className="w-16 shrink-0 text-right font-mono text-xs text-sky-300">
                                            {pitch > 0 ? '+' : ''}{pitch} {t('pitch_unit')}
                                        </span>
                                    </label>
                                </div>
                            </div>

                            {fishModels.length > 0 && (
                                <div>
                                    <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                        {t('generation_model_label')}
                                    </span>
                                    <div id="generate-audio-models" className="flex flex-wrap gap-4">
                                        {fishModels.map((option) => (
                                            <label
                                                key={option.id}
                                                className="flex cursor-pointer items-center gap-2 text-sm text-gray-300 transition hover:text-white"
                                            >
                                                <input
                                                    type="radio"
                                                    name="generate-audio-model"
                                                    value={option.id}
                                                    checked={model === option.id}
                                                    onChange={() => {
                                                        setModel(option.id);
                                                        // Escolha já persiste o padrão por
                                                        // baixo (sem recarregar página)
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
                        </div>
                    )}

                    <div className="mt-5">
                        <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('voice_search_label')}
                        </span>
                        <div className="relative max-w-md">
                            <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"/>
                            <input
                                id="generate-audio-voice-search"
                                type="text"
                                value={voiceQuery}
                                onChange={(e) => setVoiceQuery(e.target.value)}
                                placeholder={t('voice_search_placeholder')}
                                autoComplete="off"
                                className="w-full rounded-md border border-white/10 bg-gray-900 py-2 pl-9 pr-3 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                            />
                        </div>
                    </div>

                    <div className="mt-5">
                    <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                        {t('speakers_label')}
                    </span>

                        {searchActive && shownSpeakers.length === 0 && shownOtherVoices.length === 0 ? (
                            <p id="generate-audio-voice-search-empty" className="py-6 text-center text-sm text-gray-500">
                                {t('voice_search_no_results')}
                            </p>
                        ) : speakers.length === 0 ? (
                            <div
                                id="generate-audio-no-speakers"
                                className="flex flex-col items-center gap-2 rounded-xl border border-dashed border-white/10 bg-gray-900/50 py-10 text-center text-sm text-gray-500"
                            >
                                <Mic size={32} className="text-gray-700"/>
                                {t('no_speakers')}
                                <span className="text-xs">
                                {t('no_speakers_hint')}
                            </span>
                            </div>
                        ) : !searchActive && availableSpeakers.length === 0 ? (
                            <div className="flex flex-col items-center gap-2 rounded-xl border border-dashed border-white/10 bg-gray-900/50 py-10 text-center text-sm text-gray-500">
                                <Mic size={32} className="text-gray-700"/>
                                {t('no_voices_for_engine', {engine: engine?.label})}
                                <span className="text-xs">
                                    {engine?.kind === 'local' ? t('local_engine_voices_hint') : t('switch_engine_hint')}
                                </span>
                            </div>
                        ) : (
                            <div id="generate-audio-speakers" className="grid grid-cols-3 gap-3">
                                {shownSpeakers.map((speaker) => {
                                    const selected = selectedTrackId === speaker.trackId;
                                    return (
                                        <button
                                            key={speaker.trackId}
                                            type="button"
                                            onClick={() => {
                                                setSelectedTrackId(speaker.trackId);
                                                setSelectedOtherVoiceId(null);
                                            }}
                                            className={`flex items-center gap-3 rounded-xl border px-3 py-3 text-left transition ${
                                                selected
                                                    ? 'border-sky-400 bg-sky-500/10 ring-2 ring-sky-400'
                                                    : 'border-transparent bg-gray-900/50 hover:border-white/10 hover:bg-white/5'
                                            }`}
                                        >
                                            {speaker.avatarUrl ? (
                                                <img
                                                    src={speaker.avatarUrl}
                                                    alt={speaker.voiceName}
                                                    className="h-10 w-10 shrink-0 rounded-full object-cover"
                                                />
                                            ) : (
                                                <span
                                                    className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-sky-500/20 text-sm font-semibold text-sky-400">
                                                {speaker.voiceName.slice(0, 1).toUpperCase()}
                                                </span>
                                            )}
                                            <span className="min-w-0">
                                            <span className="block truncate text-sm font-medium text-white">
                                                {speaker.voiceName}
                                            </span>
                                            <span className="block truncate text-xs text-gray-500">
                                                {speaker.trackName}
                                            </span>
                                                {stsWarningFor(speaker.voiceId) ? (
                                                    <span className="mt-0.5 block truncate text-[11px] text-amber-300">
                                                        {stsWarningFor(speaker.voiceId)}
                                                    </span>
                                                ) : null}
                                        </span>
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    {(searchActive ? shownOtherVoices.length > 0 : availableOtherVoices.length > 0) && (
                        <div className="mt-5">
                            <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('other_voices')}
                            </span>
                            <div id="generate-audio-other-voices" className="grid grid-cols-3 gap-3">
                                {shownOtherVoices.map((voice) => {
                                    const selected = selectedOtherVoiceId === voice.id;
                                    return (
                                        <div
                                            key={voice.id}
                                            className={`rounded-xl border p-3 transition ${
                                                selected
                                                    ? 'border-sky-400 bg-sky-500/10 ring-2 ring-sky-400'
                                                    : 'border-transparent bg-gray-900/50 hover:border-white/10'
                                            }`}
                                        >
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setSelectedOtherVoiceId(voice.id);
                                                    setSelectedTrackId(null);
                                                }}
                                                className="flex w-full items-center gap-3 text-left"
                                            >
                                                {voice.avatar_url ? (
                                                    <img
                                                        src={voice.avatar_url}
                                                        alt={voice.name}
                                                        className="h-10 w-10 shrink-0 rounded-full object-cover"
                                                    />
                                                ) : (
                                                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-emerald-500/20 text-sm font-semibold text-emerald-400">
                                                        {voice.name.slice(0, 1).toUpperCase()}
                                                    </span>
                                                )}
                                                <span className="min-w-0">
                                                    <span className="block truncate text-sm font-medium text-white">
                                                        {voice.name}
                                                    </span>
                                                    <span className="block text-[11px] text-gray-500">
                                                        {`Fish ${voice.capabilities.fish ? '✓' : '—'} · Local ${voice.capabilities.local ? '✓' : '—'}`}
                                                    </span>
                                                    {stsWarningFor(voice.id) && (
                                                        <span className="block text-[11px] text-amber-300">
                                                            {stsWarningFor(voice.id)}
                                                        </span>
                                                    )}
                                                </span>
                                            </button>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </div>

                <div className="mt-4 flex shrink-0 items-center justify-between border-t border-white/10 pt-4">
                    <span className="text-xs text-gray-500">
                        {selectedSpeaker
                            ? t('selected_speaker', {name: selectedSpeaker.voiceName})
                            : selectedOtherVoice
                                ? t('selected_voice', {name: selectedOtherVoice.name})
                                : t('select_speaker')}
                        {needsConnection && engine ? t('footer_connect', {engine: engine.label}) : ''}
                    </span>
                    <div className="flex gap-3">
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={processing}
                            className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {t('cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={() => void submit()}
                            disabled={
                                processing
                                || needsConnection
                                || !text.trim()
                                || (selectedSpeaker === null && selectedOtherVoice === null)
                            }
                            className="rounded-md bg-sky-500 px-6 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {processing ? t('generating') : t('generate')}
                        </button>
                    </div>
                </div>
            </div>
        </Modal>
    );
}
