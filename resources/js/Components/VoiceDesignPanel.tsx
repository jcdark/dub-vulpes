import {AlertCircle, Download, HardDriveUpload, Loader2, Pause, Play, ScanSearch, UserPlus} from 'lucide-react';
import {FormEvent, useEffect, useRef, useState} from 'react';
import axios from 'axios';
import {useTranslation} from 'react-i18next';
import {localeField} from '@/i18n';

interface Candidate {
    id: string;
    index: number;
    audio_base64: string;
    sample_rate: number;
    duration_ms: number;
}

interface DesignEngines {
    fish: boolean;
    elevenlabs: boolean;
    qwen3: boolean;
    omnivoice: boolean;
}

interface VoiceDescriptor {
    id: number;
    name_pt: string;
    name_en: string;
    name_es?: string;
    name_fr?: string;
    name_ch?: string;
}

interface VoiceDesignPanelProps {
    /** Presente → mostra "Usar voz como referência" em cada candidata. */
    onUseAsReference?: (file: File, previewText: string) => void;
    /** Presente → mostra "Criar voz local" em cada candidata (dublagem). */
    onCreateLocalVoice?: (file: File, previewText: string) => void;
    /** Modo compacto para uso dentro de abas/modais menores. */
    compact?: boolean;
}

const ENGINE_OPTIONS: {value: keyof DesignEngines; labelKey: string}[] = [
    {value: 'fish', labelKey: 'voice_design.engine_fish'},
    {value: 'elevenlabs', labelKey: 'voice_design.engine_elevenlabs'},
    {value: 'qwen3', labelKey: 'voice_design.engine_qwen3'},
    {value: 'omnivoice', labelKey: 'voice_design.engine_omnivoice'},
];

const LANGUAGES = [
    {value: '', labelKey: 'voice_design.language_auto'},
    {value: 'pt-BR', labelKey: 'voice_design.language_pt_br'},
    {value: 'pt-PT', labelKey: 'voice_design.language_pt_pt'},
    {value: 'en', labelKey: 'voice_design.language_en'},
    {value: 'es', labelKey: 'voice_design.language_es'},
    {value: 'ja', labelKey: 'voice_design.language_ja'},
    {value: 'zh', labelKey: 'voice_design.language_zh'},
];

/** Remove acentos e caixa para o filtro digitar "narrador" achar "Narradora". */
const normalizeText = (value: string) =>
    value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

/** Palavra em digitação na posição do cursor (vazio quando o cursor está num espaço). */
const tokenBeforeCaret = (text: string, caret: number) =>
    text.slice(0, caret).match(/[^\s,;:.!?]+$/)?.[0] ?? '';

/**
 * Criação de voz por descrição ("Descreva como você quer a voz") com escolha
 * do motor: Fish Audio, ElevenLabs ou um local (Qwen3 TTS no ai-runner /
 * OmniVoice no sidecar próprio). As nuvens só aparecem com a chave de API
 * configurada; cada candidata pode virar uma voz de referência quando o
 * painel recebe onUseAsReference. A descrição tem autocomplete com o
 * catálogo de voice_descriptors (lista em português, insere o nome em
 * inglês).
 */
export default function VoiceDesignPanel({onUseAsReference, onCreateLocalVoice, compact = false}: VoiceDesignPanelProps) {
    const {t, i18n} = useTranslation();
    const [engines, setEngines] = useState<DesignEngines | null>(null);
    const [engine, setEngine] = useState<keyof DesignEngines>('qwen3');
    const [instruction, setInstruction] = useState('');
    const [language, setLanguage] = useState('');
    const [speed, setSpeed] = useState(1);
    const [referenceText, setReferenceText] = useState('');
    const [count, setCount] = useState(4);
    const [candidates, setCandidates] = useState<Candidate[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [submitting, setSubmitting] = useState(false);
    const [playingId, setPlayingId] = useState<string | null>(null);
    const audioRef = useRef<HTMLAudioElement | null>(null);

    // Autocomplete da descrição (voice_descriptors)
    const [descriptors, setDescriptors] = useState<VoiceDescriptor[]>([]);
    const [dropdownOpen, setDropdownOpen] = useState(false);
    const [dropdownToken, setDropdownToken] = useState('');
    const [highlightIndex, setHighlightIndex] = useState(0);
    const instructionRef = useRef<HTMLTextAreaElement | null>(null);
    const dropdownCloseTimer = useRef<number | null>(null);
    // Análise local de voz real: o áudio enviado vira a descrição do campo
    const [analyzing, setAnalyzing] = useState(false);
    const analyzeInputRef = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        axios
            .get(route('voices.designEngines'))
            .then(({data}) => {
                const flags = data as DesignEngines;
                setEngines(flags);
                // Padrão: primeira nuvem conectada; senão o Qwen3 (local)
                const available = ENGINE_OPTIONS.filter((option) => flags[option.value]);
                setEngine(available[0]?.value ?? 'qwen3');
            })
            // Endpoint falhou: não oferecer engines às cegas — o runner pode
            // estar inativo (pacote sem o ambiente IA preparado) e o submit
            // viraria erro genérico.
            .catch(() => setEngines({fish: false, elevenlabs: false, qwen3: false, omnivoice: false}));

        axios
            .get(route('voiceDescriptors.options'))
            .then(({data}) => setDescriptors((data.descriptors ?? []) as VoiceDescriptor[]))
            .catch(() => setDescriptors([]));
    }, []);

    // Teto do texto da prévia por engine: o Fish (Dub Vulpes) aceita menos
    // texto que os locais (pedido do dono, 16/11/2026) — declarado ANTES dos
    // efeitos que o usam (TDZ derrubava o painel e apagava a tela)
    const previewMax = engine === 'fish' ? 150 : 600;

    // Fecha o dropdown ao clicar fora do campo
    useEffect(() => {
        if (!dropdownOpen) return;
        const close = () => setDropdownOpen(false);
        window.addEventListener('click', close);
        return () => window.removeEventListener('click', close);
    }, [dropdownOpen]);

    // Troca para engine com teto menor: corta o texto que passou do novo limite
    useEffect(() => {
        setReferenceText((text) => text.slice(0, previewMax));
    }, [previewMax]);

    const filteredDescriptors = descriptors.filter((descriptor) => {
        const token = normalizeText(dropdownToken);
        if (token === '') return true;

        return (
            normalizeText(localeField(descriptor, 'name', i18n.language)).includes(token)
            || normalizeText(descriptor.name_en).includes(token)
        );
    });

    const openDropdownAtCaret = (text: string, caret: number) => {
        setDropdownToken(tokenBeforeCaret(text, caret));
        setHighlightIndex(0);
        setDropdownOpen(true);
    };

    const closeDropdown = () => setDropdownOpen(false);

    const selectDescriptor = (descriptor: VoiceDescriptor) => {
        const el = instructionRef.current;
        const text = instruction;
        const caret = el?.selectionStart ?? text.length;
        const token = tokenBeforeCaret(text, caret);
        const start = caret - token.length;

        // substitui a palavra parcial pela descrição em inglês + espaço
        const next = text.slice(0, start) + descriptor.name_en + ' ' + text.slice(caret);
        const nextCaret = start + descriptor.name_en.length + 1;

        setInstruction(next);
        closeDropdown();
        setTimeout(() => {
            el?.focus();
            el?.setSelectionRange(nextCaret, nextCaret);
        }, 0);
    };

    const handleInstructionKeyDown = (event: React.KeyboardEvent<HTMLTextAreaElement>) => {
        if (!dropdownOpen || filteredDescriptors.length === 0) return;

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setHighlightIndex((prev) => Math.min(prev + 1, filteredDescriptors.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setHighlightIndex((prev) => Math.max(prev - 1, 0));
        } else if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            selectDescriptor(filteredDescriptors[highlightIndex] ?? filteredDescriptors[0]);
        } else if (event.key === 'Escape') {
            closeDropdown();
        }
    };

    const handleInstructionChange = (event: React.ChangeEvent<HTMLTextAreaElement>) => {
        setInstruction(event.target.value);
        openDropdownAtCaret(event.target.value, event.target.selectionStart ?? event.target.value.length);
    };

    const handleInstructionBlur = () => {
        // atraso mínimo para o clique em uma opção vencer o blur
        if (dropdownCloseTimer.current !== null) window.clearTimeout(dropdownCloseTimer.current);
        dropdownCloseTimer.current = window.setTimeout(closeDropdown, 120);
    };

    const handleAnalyzeFile = async (event: React.ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        if (analyzeInputRef.current) analyzeInputRef.current.value = '';
        if (!file) return;

        setAnalyzing(true);
        setErrors({});
        try {
            const form = new FormData();
            form.append('audio', file);
            const {data} = await axios.post(route('voices.analyzeVoice'), form);
            setInstruction(String(data?.description ?? ''));
            setDropdownOpen(false);
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            setErrors(response?.errors ?? {api: response?.message ?? t('voice_design.analyze_error')});
        } finally {
            setAnalyzing(false);
        }
    };

    const availableEngines = engines
        ? ENGINE_OPTIONS.filter((option) => engines[option.value])
        : ENGINE_OPTIONS;

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setErrors({});
        setSubmitting(true);
        setCandidates([]);

        try {
            const response = await axios.post(route('voices.design'), {
                engine,
                instruction,
                reference_text: referenceText || null,
                language: engine === 'elevenlabs' ? null : (language || null),
                n: count,
                speed: engine === 'fish' ? speed : null,
            });

            setCandidates(response.data?.candidates ?? []);
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            setErrors(data?.errors ?? {api: data?.message ?? t('voice_design.create_error')});
        } finally {
            setSubmitting(false);
        }
    };

    const decodeWav = (candidate: Candidate) => {
        const binary = atob(candidate.audio_base64);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);

        return new File([bytes], `voz-candidata-${candidate.index + 1}.wav`, {type: 'audio/wav'});
    };

    const playCandidate = (candidate: Candidate) => {
        if (playingId === candidate.id) {
            stopAudio();
            return;
        }
        stopAudio();
        const url = URL.createObjectURL(new Blob([decodeWav(candidate)], {type: 'audio/wav'}));
        const audio = new Audio(url);
        audio.onended = () => {
            URL.revokeObjectURL(url);
            setPlayingId(null);
        };
        audioRef.current = audio;
        setPlayingId(candidate.id);
        audio.play().catch(() => URL.revokeObjectURL(url));
    };

    const stopAudio = () => {
        audioRef.current?.pause();
        audioRef.current = null;
        setPlayingId(null);
    };

    const downloadCandidate = (candidate: Candidate) => {
        const url = URL.createObjectURL(new Blob([decodeWav(candidate)], {type: 'audio/wav'}));
        const link = document.createElement('a');
        link.href = url;
        link.download = `voz-candidata-${candidate.index + 1}.wav`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    };

    const useAsReference = (candidate: Candidate) => {
        stopAudio();
        // Texto da prévia junto: a candidata FOI gerada falando esse texto
        onUseAsReference?.(decodeWav(candidate), referenceText);
    };

    const createLocalVoice = (candidate: Candidate) => {
        stopAudio();
        // Texto da prévia junto: entra como "Texto do clipe" na criação
        onCreateLocalVoice?.(decodeWav(candidate), referenceText);
    };

    return (
        <form onSubmit={submit} className={compact ? 'flex flex-col gap-3' : 'flex flex-col gap-4'}>
            <label className="flex flex-col gap-1">
                <span className="text-xs font-medium text-gray-300">{t('voice_design.engine_label')}</span>
                <select
                    value={engine}
                    onChange={(e) => setEngine(e.target.value as keyof DesignEngines)}
                    className="rounded-md border border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                >
                    {availableEngines.map((option) => (
                        <option key={option.value} value={option.value}>
                            {t(option.labelKey)}
                        </option>
                    ))}
                </select>
                {engines && availableEngines.length === 0 && (
                    <span className="text-xs text-amber-400/80">
                        {t('voice_design.no_engines_available')}
                    </span>
                )}
                {engines && availableEngines.length > 0 && engines.fish === false && engines.elevenlabs === false && (
                    <span className="text-xs text-gray-500">
                        {t('voice_design.no_cloud_keys')}
                    </span>
                )}
            </label>

            <label className="flex flex-col gap-1">
                <span className="text-xs font-medium text-gray-300">{t('voice_design.count_label')}</span>
                <select
                    value={count}
                    onChange={(e) => setCount(Number(e.target.value))}
                    className="rounded-md border border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                >
                    {[1, 2, 3, 4].map((value) => (
                        <option key={value} value={value}>
                            {t('voice_design.count_option', {count: value})}
                        </option>
                    ))}
                </select>
            </label>

            <div className="relative flex flex-col gap-1">
                <div className="flex items-center justify-between gap-2">
                    <label htmlFor="voice-instruction" className="text-xs font-medium text-gray-300">
                        {t('voice_design.instruction_label')}
                    </label>
                    <button
                        type="button"
                        onClick={() => analyzeInputRef.current?.click()}
                        disabled={analyzing}
                        title={t('voice_design.analyze_title')}
                        className="inline-flex shrink-0 items-center gap-1 rounded-md border border-violet-500/40 px-2 py-1 text-xs text-violet-300 transition hover:bg-violet-500/10 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {analyzing ? <Loader2 size={12} className="animate-spin"/> : <ScanSearch size={12}/>}
                        {analyzing ? t('voice_design.analyze_loading') : t('voice_design.analyze_button')}
                    </button>
                    <input
                        ref={analyzeInputRef}
                        type="file"
                        accept="audio/*"
                        className="hidden"
                        onChange={handleAnalyzeFile}
                    />
                </div>
                <textarea
                    ref={instructionRef}
                    id="voice-instruction"
                    value={instruction}
                    onChange={handleInstructionChange}
                    onFocus={(event) => openDropdownAtCaret(event.target.value, event.target.selectionStart ?? event.target.value.length)}
                    onKeyDown={handleInstructionKeyDown}
                    onBlur={handleInstructionBlur}
                    onClick={(event) => {
                        event.stopPropagation();
                        openDropdownAtCaret(event.target.value, event.target.selectionStart ?? event.target.value.length);
                    }}
                    rows={4}
                    maxLength={2000}
                    required
                    placeholder={t('voice_design.instruction_placeholder')}
                    className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                />
                <span className="text-[11px] text-gray-500">
                    {t('voice_design.instruction_hint')}
                </span>
                {dropdownOpen && filteredDescriptors.length > 0 && (
                    <div
                        id="voice-descriptor-dropdown"
                        className="absolute top-full z-50 mt-1 max-h-56 w-full overflow-y-auto rounded-md border border-white/10 bg-gray-800 py-1 shadow-2xl"
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={(event) => event.stopPropagation()}
                    >
                        {filteredDescriptors.map((descriptor, index) => (
                            <button
                                key={descriptor.id}
                                type="button"
                                onClick={() => selectDescriptor(descriptor)}
                                onMouseEnter={() => setHighlightIndex(index)}
                                className={`flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm transition ${
                                    index === highlightIndex
                                        ? 'bg-sky-500/15 text-white'
                                        : 'text-gray-300 hover:bg-white/5 hover:text-white'
                                }`}
                            >
                                <span>{localeField(descriptor, 'name', i18n.language)}</span>
                                <span className="text-xs text-gray-500">
                                    [{descriptor.name_en}]
                                </span>
                            </button>
                        ))}
                    </div>
                )}
            </div>

            {engine !== 'elevenlabs' && (
                <label className="flex flex-col gap-1">
                    <span className="text-xs font-medium text-gray-300">{t('voice_design.language_label')}</span>
                    <select
                        value={language}
                        onChange={(e) => setLanguage(e.target.value)}
                        className="rounded-md border border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                    >
                        {LANGUAGES.map((lang) => (
                            <option key={lang.value} value={lang.value}>
                                {t(lang.labelKey)}
                            </option>
                        ))}
                    </select>
                </label>
            )}

            {engine === 'fish' && (
                <div className="flex flex-col gap-1">
                    <span className="text-xs font-medium text-gray-300">
                        {t('voice_design.speed_label', {speed: speed.toFixed(1)})}
                    </span>
                    <input
                        type="range"
                        min={0.5}
                        max={2}
                        step={0.1}
                        value={speed}
                        onChange={(e) => setSpeed(Number(e.target.value))}
                        className="accent-sky-500"
                    />
                </div>
            )}

            <label className="flex flex-col gap-1">
                <span className="flex items-center justify-between text-xs font-medium text-gray-300">
                    <span>{t('voice_design.preview_text_label')}</span>
                    <span className={`font-normal ${referenceText.length >= previewMax ? 'text-amber-400' : 'text-gray-500'}`}>
                        {referenceText.length}/{previewMax}
                    </span>
                </span>
                <textarea
                    value={referenceText}
                    onChange={(e) => setReferenceText(e.target.value)}
                    rows={3}
                    maxLength={previewMax}
                    placeholder={t('voice_design.preview_text_placeholder')}
                    className="rounded-md border-gray-700 bg-gray-800 px-3 py-2 text-sm text-white focus:border-sky-500 focus:ring-sky-500"
                />
                <span className="text-[11px] text-gray-500">
                    {t('voice_design.preview_text_hint')}
                </span>
            </label>

            {Object.keys(errors).length > 0 && (
                <div className="rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-400">
                    {Object.values(errors).map((err, i) => (
                        <p key={i}>{err}</p>
                    ))}
                </div>
            )}

            <div className="flex justify-end">
                <button
                    type="submit"
                    disabled={submitting || availableEngines.length === 0}
                    className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {submitting ? <Loader2 size={14} className="animate-spin"/> : <Play size={14}/>}
                    {submitting ? t('voice_design.generating') : t('voice_design.create_button')}
                </button>
            </div>

            {candidates.length > 0 && (
                <div className="flex flex-col gap-2 border-t border-white/10 pt-3">
                    <h3 className="text-sm font-medium text-white">
                        {t('voice_design.candidates_title')}
                    </h3>
                    {candidates.map((candidate) => (
                        <div
                            key={candidate.id}
                            className="flex items-center justify-between gap-2 rounded-md border border-white/10 bg-gray-800/60 px-3 py-2"
                        >
                            <span className="text-xs text-gray-400">
                                {t('voice_design.candidate', {
                                    index: candidate.index + 1,
                                    duration: (candidate.duration_ms / 1000).toFixed(1),
                                })}
                            </span>
                            <div className="flex items-center gap-1">
                                {onUseAsReference && (
                                    <button
                                        type="button"
                                        onClick={() => useAsReference(candidate)}
                                        className="inline-flex items-center gap-1 rounded-md border border-sky-500/40 px-2 py-1 text-xs text-sky-300 transition hover:bg-sky-500/10"
                                        title={t('voice_design.use_as_reference_title')}
                                    >
                                        <UserPlus size={12}/>
                                        {t('voice_design.use_as_reference')}
                                    </button>
                                )}
                                {onCreateLocalVoice && (
                                    <button
                                        type="button"
                                        onClick={() => createLocalVoice(candidate)}
                                        className="inline-flex items-center gap-1 rounded-md border border-emerald-500/40 px-2 py-1 text-xs text-emerald-300 transition hover:bg-emerald-500/10"
                                        title={t('voice_design.create_local_title')}
                                    >
                                        <HardDriveUpload size={12}/>
                                        {t('voice_design.create_local')}
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() => playCandidate(candidate)}
                                    className="flex h-8 w-8 items-center justify-center rounded-full text-gray-300 transition hover:bg-white/10 hover:text-white"
                                    title={playingId === candidate.id ? t('voice_design.stop') : t('voice_design.listen')}
                                >
                                    {playingId === candidate.id ? <Pause size={14}/> : <Play size={14} className="ml-0.5"/>}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => downloadCandidate(candidate)}
                                    className="flex h-8 w-8 items-center justify-center rounded-full text-gray-300 transition hover:bg-white/10 hover:text-white"
                                    title={t('voice_design.download')}
                                >
                                    <Download size={14}/>
                                </button>
                            </div>
                        </div>
                    ))}
                    <p className="flex items-center gap-1 text-xs text-gray-600">
                        <AlertCircle size={11}/>
                        {t('voice_design.duration_hint')}
                    </p>
                </div>
            )}
        </form>
    );
}
