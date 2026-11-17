import Modal from '@/Components/Modal';
import AvatarCropper from '@/Components/AvatarCropper';
import VoiceCard from '@/Components/VoiceCard';
import VoiceDesignPanel from '@/Components/VoiceDesignPanel';
import VoiceRecorderButton from '@/Components/VoiceRecorderButton';
import EditReferenceVoiceModal, {EditableReferenceVoice} from '@/Components/Editor/EditReferenceVoiceModal';
import StsCalibrationPanel from '@/Components/Editor/StsCalibrationPanel';
import type {FishVoice} from '@/Pages/Voices/Index';
import {AudioLines, CheckCircle2, Clock3, CloudDownload, Image as ImageIcon, Loader2, Music, Pencil, Play, Plus, Search, Trash2, UserRound, X} from 'lucide-react';
import {KeyboardEvent as ReactKeyboardEvent, useEffect, useRef, useState} from 'react';
import axios from 'axios';
import {useTranslation} from 'react-i18next';
import {appAlert, appConfirm} from '@/Components/Dialog';

export interface ReferenceVoiceOption {
    id: number;
    name: string;
    avatar_url: string | null;
    audio_url: string;
}

interface ElevenVoice {
    id: number;
    name: string;
    category: string | null;
    preview_url: string | null;
}

interface ReferenceVoiceModalProps {
    show: boolean;
    trackName: string;
    current?: ReferenceVoiceOption | null;
    onClose: () => void;
    /** Seleciona a voz de referência (null = remover vínculo). */
    onSelect: (voice: ReferenceVoiceOption | null) => void;
}

/** Busca de voz: sem acentos e minúsculas (regra para todo seletor de voz). */
const normalizeText = (value: string) =>
    value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

/** Linha de voz: avatar + nome + player da amostra (resultados e recentes). */
function VoiceRow({
    voice,
    highlighted,
    onHover,
    onChoose,
    listenTitle,
    onMenu,
}: {
    voice: ReferenceVoiceOption;
    highlighted: boolean;
    onHover: () => void;
    onChoose: () => void;
    listenTitle: string;
    onMenu?: (voice: ReferenceVoiceOption, x: number, y: number) => void;
}) {
    return (
        <button
            type="button"
            onClick={onChoose}
            onMouseEnter={onHover}
            onContextMenu={onMenu ? (e) => {
                e.preventDefault();
                e.stopPropagation();
                onMenu(voice, e.clientX, e.clientY);
            } : undefined}
            className={`flex w-full items-center gap-2.5 rounded-lg border px-3 py-2.5 text-left text-sm transition ${
                highlighted
                    ? 'border-sky-400/60 bg-sky-500/10 text-white'
                    : 'border-white/10 text-gray-300 hover:border-white/20 hover:bg-white/5'
            }`}
        >
            {voice.avatar_url ? (
                <img src={voice.avatar_url} alt={voice.name} className="h-8 w-8 shrink-0 rounded-full object-cover"/>
            ) : (
                <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-sky-500/20 text-xs font-semibold text-sky-400">
                    {voice.name.slice(0, 1).toUpperCase()}
                </span>
            )}
            <span className="min-w-0 flex-1 truncate font-medium">{voice.name}</span>
            <span
                className="shrink-0 text-gray-500"
                title={listenTitle}
                onClick={(e) => e.stopPropagation()}
            >
                <audio controls preload="none" src={voice.audio_url} className="h-8 w-44"/>
            </span>
        </button>
    );
}

/**
 * Voz de referência da track de áudio (timbre-alvo do STS na estratégia
 * TTS+STS): modal grande (75% da tela) com a voz usada atualmente no topo e,
 * abaixo, a busca — clicar no campo já abre TODAS as vozes e o texto digitado
 * filtra na hora (client-side, sem acento/caixa). Em repouso (sem foco e sem
 * texto) mostra as vozes usadas recentemente nos projetos do usuário.
 */
export default function ReferenceVoiceModal({
    show,
    trackName,
    current = null,
    onClose,
    onSelect,
}: ReferenceVoiceModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'reference_voice'});
    // Tradutor sem keyPrefix para chaves fora do bloco reference_voice.*
    const {t: tRoot} = useTranslation('translation');
    const [query, setQuery] = useState('');
    const [allVoices, setAllVoices] = useState<ReferenceVoiceOption[] | null>(null);
    const [recentVoices, setRecentVoices] = useState<ReferenceVoiceOption[]>([]);
    const [searchFocused, setSearchFocused] = useState(false);
    const [highlight, setHighlight] = useState(-1);
    const [addOpen, setAddOpen] = useState(false);
    // Menu de contexto das linhas: Editar/Excluir a voz de referência
    const [rowMenu, setRowMenu] = useState<{x: number; y: number; voice: ReferenceVoiceOption} | null>(null);
    const [editingVoice, setEditingVoice] = useState<ReferenceVoiceOption | null>(null);

    const inputRef = useRef<HTMLInputElement>(null);
    const blurTimer = useRef<number | null>(null);

    useEffect(() => {
        if (show) {
            setQuery('');
            setAllVoices(null);
            setRecentVoices([]);
            setSearchFocused(false);
            setHighlight(-1);
            setAddOpen(false);

            // Biblioteca completa (dropdown ao clicar) + usadas recentemente
            axios.get(route('referenceVoices.all'))
                .then(({data}) => setAllVoices((data?.voices ?? []) as ReferenceVoiceOption[]))
                .catch(() => setAllVoices([]));
            axios.get(route('referenceVoices.recent'))
                .then(({data}) => setRecentVoices((data?.voices ?? []) as ReferenceVoiceOption[]))
                .catch(() => setRecentVoices([]));
        }
    }, [show]);

    // Dropdown aberto = campo em foco OU texto digitado
    const dropdownOpen = searchFocused || query.trim() !== '';

    // Fecha o menu de contexto da linha em clique/scroll fora dele
    useEffect(() => {
        if (!rowMenu) return;
        const close = () => setRowMenu(null);
        window.addEventListener('click', close);
        window.addEventListener('scroll', close, true);
        return () => {
            window.removeEventListener('click', close);
            window.removeEventListener('scroll', close, true);
        };
    }, [rowMenu]);

    /** Exclui a voz de referência direto do menu da linha. */
    const deleteRowVoice = async (voice: ReferenceVoiceOption) => {
        const confirmed = await appConfirm(
            tRoot('voices.reference_delete_confirm', {name: voice.name}),
            {danger: true, confirmLabel: tRoot('voices.reference_delete_button')},
        );
        if (!confirmed) return;
        try {
            await axios.delete(route('referenceVoices.destroy', voice.id));
            setAllVoices((prev) => (prev ?? []).filter((item) => item.id !== voice.id));
            setRecentVoices((prev) => prev.filter((item) => item.id !== voice.id));
        } catch (requestError) {
            const data = (requestError as {response?: {data?: {message?: string}}})?.response?.data;
            await appAlert(data?.message ?? tRoot('voices.reference_update_error'), {danger: true});
        }
    };

    // Filtro client-side: sem acentos e sem caixa alta (mesma regra dos outros seletores)
    const needle = normalizeText(query).trim();
    const visible = (allVoices ?? []).filter((voice) =>
        needle === '' || normalizeText(voice.name).includes(needle));

    const choose = (voice: ReferenceVoiceOption) => {
        // Mantém o modal aberto: a voz escolhida sobe para o card "atual"
        // acima da busca (o usuário confere a amostra e fecha quando quiser)
        onSelect(voice);
        setQuery('');
        setHighlight(-1);
        inputRef.current?.blur();
        setSearchFocused(false);
    };

    const handleKeyDown = (e: ReactKeyboardEvent<HTMLInputElement>) => {
        if (!dropdownOpen || visible.length === 0) return;

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setHighlight((h) => (h + 1) % visible.length);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setHighlight((h) => (h <= 0 ? visible.length - 1 : h - 1));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            choose(visible[highlight >= 0 ? highlight : 0]);
        } else if (e.key === 'Escape') {
            inputRef.current?.blur();
        }
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="full" dark style={{width: '75vw', maxWidth: '75vw'}}>
            <div className="p-6" style={{height: '75vh', display: 'flex', flexDirection: 'column', gap: '1rem'}}>
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                            <AudioLines size={20} className="text-sky-400"/>
                            {t('title')}
                        </h2>
                        <p className="mt-1 text-sm text-gray-500">
                            {t('subtitle_prefix')}
                            <span className="text-gray-300"> “{trackName}”</span> {t('subtitle_suffix')}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-full p-1.5 text-gray-400 transition hover:bg-white/10 hover:text-white"
                        title={t('close')}
                    >
                        <X size={18}/>
                    </button>
                </div>

                {/* Voz vinculada atualmente à track — acima da busca */}
                {current ? (
                    <div className="shrink-0 rounded-xl border border-sky-500/30 bg-sky-500/5 p-3">
                        <span className="mb-2 block text-[11px] font-medium uppercase tracking-wide text-sky-300">
                            {t('current_for_track')}
                        </span>
                        <div className="flex items-center gap-3">
                            {current.avatar_url ? (
                                <img src={current.avatar_url} alt={current.name} className="h-9 w-9 rounded-full object-cover ring-2 ring-sky-400"/>
                            ) : (
                                <span className="flex h-9 w-9 items-center justify-center rounded-full bg-sky-500/20 text-sky-300 ring-2 ring-sky-400">
                                    <UserRound size={16}/>
                                </span>
                            )}
                            <div className="min-w-0 flex-1">
                                <span className="block truncate text-sm font-medium text-white">{current.name}</span>
                                <audio controls preload="none" src={current.audio_url} className="mt-1 h-8 w-full max-w-[16rem]"/>
                            </div>
                            <button
                                type="button"
                                onClick={() => onSelect(null)}
                                className="inline-flex items-center gap-1.5 rounded-md border border-red-500/30 px-3 py-1.5 text-xs text-red-300 transition hover:bg-red-500/10"
                                title={t('unlink_title')}
                            >
                                <Trash2 size={13}/>
                                {t('unlink')}
                            </button>
                        </div>
                    </div>
                ) : (
                    <p className="shrink-0 rounded-xl border border-white/10 bg-gray-900/50 px-3 py-2.5 text-xs text-gray-500">
                        {t('none_linked')}
                    </p>
                )}

                {/* Calibração STS atrelada à voz vinculada (Seed-VC × Chatterbox
                    VC): sem voz na track o painel não aparece; trocar a voz
                    recarrega a configuração dela */}
                <StsCalibrationPanel show={show} referenceVoiceId={current?.id ?? null}/>

                {/* Busca por nome: clicar já abre TODAS as vozes; digitar filtra */}
                <div className="flex shrink-0 gap-2">
                    <div className="relative flex-1">
                        <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"/>
                        <input
                            ref={inputRef}
                            type="text"
                            value={query}
                            onChange={(e) => {
                                setQuery(e.target.value);
                                setHighlight(-1);
                            }}
                            onKeyDown={handleKeyDown}
                            onFocus={() => {
                                if (blurTimer.current !== null) window.clearTimeout(blurTimer.current);
                                setSearchFocused(true);
                            }}
                            onBlur={() => {
                                // atraso mínimo para o clique numa voz registrar
                                blurTimer.current = window.setTimeout(() => setSearchFocused(false), 150);
                            }}
                            placeholder={t('search_placeholder')}
                            autoComplete="off"
                            className="w-full rounded-md border border-white/10 bg-gray-900 py-2 pl-9 pr-3 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                        />
                    </div>

                    <button
                        type="button"
                        onClick={() => setAddOpen(true)}
                        className="inline-flex items-center gap-1.5 rounded-md bg-sky-500 px-3 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400"
                        title={t('add_title')}
                    >
                        <Plus size={15}/>
                        {t('add')}
                    </button>
                </div>

                {/* Área de resultados: dropdown completo quando aberto; em
                    repouso, as vozes usadas recentemente */}
                <div className="min-h-0 flex-1 overflow-y-auto pr-1">
                    {dropdownOpen ? (
                        allVoices === null ? (
                            <p className="flex items-center justify-center gap-2 py-10 text-sm text-gray-500">
                                <Loader2 size={14} className="animate-spin"/>
                                {t('searching')}
                            </p>
                        ) : visible.length === 0 ? (
                            <p className="py-10 text-center text-sm text-gray-500">
                                {needle === ''
                                    ? t('library_empty')
                                    : t('none_found_use_add')}
                            </p>
                        ) : (
                            <div
                                className="grid grid-cols-1 gap-2 lg:grid-cols-2"
                                onMouseLeave={() => setHighlight(-1)}
                            >
                                {visible.map((voice, index) => (
                                    <VoiceRow
                                        key={voice.id}
                                        voice={voice}
                                        highlighted={highlight === index}
                                        onHover={() => setHighlight(index)}
                                        onChoose={() => choose(voice)}
                                        listenTitle={t('listen_sample')}
                                        onMenu={(item, x, y) => setRowMenu({x, y, voice: item})}
                                    />
                                ))}
                            </div>
                        )
                    ) : recentVoices.length > 0 ? (
                        <div>
                            <span className="mb-2 flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wide text-gray-500">
                                <Clock3 size={12}/>
                                {t('recent_section')}
                            </span>
                            <div className="grid grid-cols-1 gap-2 lg:grid-cols-2">
                                {recentVoices.map((voice) => (
                                    <VoiceRow
                                        key={voice.id}
                                        voice={voice}
                                        highlighted={false}
                                        onHover={() => undefined}
                                        onChoose={() => choose(voice)}
                                        listenTitle={t('listen_sample')}
                                        onMenu={(item, x, y) => setRowMenu({x, y, voice: item})}
                                    />
                                ))}
                            </div>
                            <p className="mt-3 text-center text-xs text-gray-600">
                                {t('search_idle_hint')}
                            </p>
                        </div>
                    ) : (
                        <div className="flex h-full flex-col items-center justify-center gap-2 py-10 text-center text-sm text-gray-600">
                            <Search size={28} className="text-gray-700"/>
                            {t('search_idle_hint')}
                        </div>
                    )}
                </div>

                <div className="flex shrink-0 justify-end border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                    >
                        {t('close')}
                    </button>
                </div>
            </div>

            {/* Menu de contexto da linha (Editar/Excluir) */}
            {rowMenu && (
                <div
                    className="fixed z-[70] w-44 overflow-hidden rounded-md border border-white/10 bg-gray-900 py-1 shadow-lg"
                    style={{
                        left: Math.min(rowMenu.x, window.innerWidth - 190),
                        top: Math.min(rowMenu.y, window.innerHeight - 120),
                    }}
                    onClick={(e) => e.stopPropagation()}
                >
                    <button
                        type="button"
                        onClick={() => {
                            setEditingVoice(rowMenu.voice);
                            setRowMenu(null);
                        }}
                        className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-300 transition hover:bg-white/10 hover:text-white"
                    >
                        <Pencil size={14} />
                        Editar
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            const voice = rowMenu.voice;
                            setRowMenu(null);
                            void deleteRowVoice(voice);
                        }}
                        className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-red-400 transition hover:bg-red-500/10"
                    >
                        <Trash2 size={14} />
                        Excluir
                    </button>
                </div>
            )}

            {/* Edição completa da voz de referência */}
            <EditReferenceVoiceModal
                show={editingVoice !== null}
                voice={editingVoice}
                onClose={() => setEditingVoice(null)}
                onSaved={(updated) => {
                    setAllVoices((prev) => (prev ?? []).map((item) =>
                        item.id === updated.id ? {...item, ...updated} : item,
                    ));
                    setEditingVoice(null);
                }}
            />

            {/* Cadastro de nova voz de referência */}
            <AddReferenceVoiceModal
                show={addOpen}
                onClose={() => setAddOpen(false)}
                onCreated={(voice) => {
                    setAddOpen(false);
                    choose(voice);
                }}
            />
        </Modal>
    );
}

interface AddReferenceVoiceModalProps {
    show: boolean;
    onClose: () => void;
    onCreated: (voice: ReferenceVoiceOption) => void;
    /** Áudio que já entra anexado (ex.: candidata do "Criar Voz"). */
    initialAudio?: File | null;
    /** Avatar que já entra pronto (ex.: frame do vídeo capturado no editor). */
    initialAvatar?: File | Blob | null;
}

type SourceTab = 'fish' | 'design' | 'elevenlabs';

/**
 * Cadastro de nova voz de referência: upload (nome + áudio + avatar com
 * recorte 200×200 JPG 75%) ou escolha na coluna direita em ABAS — Vozes do
 * Fish Audio (amostra baixada), Criar Voz (voice design multi-motor) e Vozes
 * do ElevenLabs (prévia baixada). As abas de catálogo só existem com a chave
 * da respectiva API configurada.
 */
export function AddReferenceVoiceModal({show, onClose, onCreated, initialAudio = null, initialAvatar = null}: AddReferenceVoiceModalProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'reference_voice'});
    // Tradutor sem keyPrefix para chaves compartilhadas fora do bloco
    // reference_voice.* (ex.: o aceite legal do clone_voice).
    const {t: tRoot} = useTranslation('translation');
    const [name, setName] = useState('');
    const [nameTouched, setNameTouched] = useState(false);
    const [audioFile, setAudioFile] = useState<File | null>(null);
    const [audioUrl, setAudioUrl] = useState<string | null>(null);
    const [audioDuration, setAudioDuration] = useState<number | null>(null);
    const [avatarBlob, setAvatarBlob] = useState<Blob | null>(null);
    const [avatarPreview, setAvatarPreview] = useState<string | null>(null);
    const [cropFile, setCropFile] = useState<File | null>(null);
    const [rightsConfirmed, setRightsConfirmed] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    // Abas da coluna direita: disponibilidade por chave de API
    const [flags, setFlags] = useState<{fish: boolean; elevenlabs: boolean} | null>(null);
    const [tab, setTab] = useState<SourceTab>('fish');

    // Aba Fish Audio
    const [fishQuery, setFishQuery] = useState('');
    const [fishItems, setFishItems] = useState<FishVoice[]>([]);
    const [fishLoading, setFishLoading] = useState(false);
    const [fishError, setFishError] = useState<string | null>(null);
    const [fishVoice, setFishVoice] = useState<FishVoice | null>(null);
    const [playingId, setPlayingId] = useState<string | null>(null);

    // Aba ElevenLabs (vozes já importadas nas Configurações)
    const [elevenFilter, setElevenFilter] = useState('');
    const [elevenVoices, setElevenVoices] = useState<ElevenVoice[]>([]);
    const [elevenLoading, setElevenLoading] = useState(false);
    const [elevenError, setElevenError] = useState<string | null>(null);
    const [elevenVoice, setElevenVoice] = useState<ElevenVoice | null>(null);
    const [playingElevenId, setPlayingElevenId] = useState<number | null>(null);

    const audioInputRef = useRef<HTMLInputElement>(null);
    const avatarInputRef = useRef<HTMLInputElement>(null);
    const previewAudioRef = useRef<HTMLAudioElement | null>(null);
    const fishSeq = useRef(0);

    const resetPreview = (next: string | null) => setAvatarPreview(next);

    useEffect(() => {
        if (!show) return;

        setName('');
        setNameTouched(false);
        setAudioFile(initialAudio);
        // Avatar pré-preenchido (frame do vídeo capturado no editor): entra
        // como se já tivesse passado pelo recorte — o usuário pode trocar
        setAvatarBlob(initialAvatar);
        resetPreview(initialAvatar ? URL.createObjectURL(initialAvatar) : null);
        setCropFile(null);
        setRightsConfirmed(false);
        setError(null);
        setFishQuery('');
        setFishItems([]);
        setFishError(null);
        setFishVoice(null);
        setPlayingId(null);
        setElevenFilter('');
        setElevenVoice(null);
        setPlayingElevenId(null);
        previewAudioRef.current?.pause();

        axios
            .get(route('voices.designEngines'))
            .then(({data}) => {
                const next = {fish: Boolean(data?.fish), elevenlabs: Boolean(data?.elevenlabs)};
                setFlags(next);
                setTab(next.fish ? 'fish' : 'design');
            })
            .catch(() => setFlags({fish: false, elevenlabs: false}));

        if (initialAudio) {
            // Candidata anexada: o usuário só completa nome/avatar
            setTab('design');
        }
    }, [show, initialAudio, initialAvatar]);

    // Player do áudio escolhido: object URL + duração lida dos metadados
    useEffect(() => {
        if (!audioFile) {
            setAudioUrl(null);
            setAudioDuration(null);

            return;
        }

        setAudioDuration(null);
        const url = URL.createObjectURL(audioFile);
        setAudioUrl(url);

        return () => URL.revokeObjectURL(url);
    }, [audioFile]);

    // Busca no catálogo Fish com debounce (mesma rota da página Vozes)
    useEffect(() => {
        if (!show || tab !== 'fish' || flags?.fish === false) return;

        const seq = ++fishSeq.current;
        setFishLoading(true);
        const timer = window.setTimeout(() => {
            axios
                .get(route('voices.search'), {params: {search: fishQuery.trim()}})
                .then(({data}) => {
                    if (seq !== fishSeq.current) return;
                    setFishItems((data?.items ?? []) as FishVoice[]);
                    setFishError(null);
                })
                .catch(() => {
                    if (seq !== fishSeq.current) return;
                    setFishItems([]);
                    setFishError(t('fish_search_error'));
                })
                .finally(() => {
                    if (seq === fishSeq.current) setFishLoading(false);
                });
        }, 350);

        return () => {
            window.clearTimeout(timer);
            setFishLoading(false);
        };
    }, [fishQuery, show, tab, flags?.fish]);

    // Vozes importadas do ElevenLabs (lista leve, uma consulta por abertura)
    useEffect(() => {
        if (!show || flags?.elevenlabs !== true) return;

        setElevenLoading(true);
        axios
            .get(route('voices.elevenlabsImported'))
            .then(({data}) => setElevenVoices((data?.voices ?? []) as ElevenVoice[]))
            .catch(() => setElevenError(t('elevenlabs_load_error')))
            .finally(() => setElevenLoading(false));
    }, [show, flags?.elevenlabs]);

    // Revoga a object URL anterior sempre que a preview muda/encerra
    useEffect(() => () => {
        previewAudioRef.current?.pause();
        if (avatarPreview) URL.revokeObjectURL(avatarPreview);
    }, [avatarPreview]);

    /** Mesmo comportamento de play da página Vozes (um áudio por vez). */
    const togglePlay = (voice: FishVoice) => {
        const sample = voice.samples?.[0];
        if (!sample) return;

        const url = sample.audio || `https://platform.r2.fish.audio/task/${sample.task_id}.mp3`;

        if (playingId === voice._id) {
            previewAudioRef.current?.pause();
            setPlayingId(null);
            return;
        }

        previewAudioRef.current?.pause();
        const audio = new Audio(url);
        audio.onended = () => setPlayingId(null);
        previewAudioRef.current = audio;
        audio.play().catch(() => setPlayingId(null));
        setPlayingId(voice._id);
    };

    const toggleElevenPlay = (voice: ElevenVoice) => {
        if (!voice.preview_url) return;

        if (playingElevenId === voice.id) {
            previewAudioRef.current?.pause();
            setPlayingElevenId(null);
            return;
        }

        previewAudioRef.current?.pause();
        const audio = new Audio(voice.preview_url);
        audio.onended = () => setPlayingElevenId(null);
        previewAudioRef.current = audio;
        audio.play().catch(() => setPlayingElevenId(null));
        setPlayingElevenId(voice.id);
    };

    const selectFishVoice = (voice: FishVoice) => {
        setFishVoice(voice);
        setElevenVoice(null);
        setAudioFile(null);
        if (!nameTouched) setName(voice.title);
    };

    const selectElevenVoice = (voice: ElevenVoice) => {
        setElevenVoice(voice);
        setFishVoice(null);
        setAudioFile(null);
        if (!nameTouched) setName(voice.name);
    };

    /** Vinda do "Criar Voz": troca a fonte para o upload com o áudio pronto. */
    const useGeneratedAudio = (file: File) => {
        setFishVoice(null);
        setElevenVoice(null);
        setAudioFile(file);
        if (!nameTouched) setName('');
    };

    const avatarPicked = (file: File | null) => {
        setCropFile(file);
        if (avatarInputRef.current) avatarInputRef.current.value = '';
    };

    /** Duração em "X min YYs" (ex.: 0 min 32s, 1 min 05s). */
    const formatDuration = (seconds: number): string => {
        if (!Number.isFinite(seconds) || seconds <= 0) return '—';
        const total = Math.round(seconds);
        const minutes = Math.floor(total / 60);
        const rest = (total % 60).toString().padStart(2, '0');

        return `${minutes} min ${rest}s`;
    };

    const audioOutOfRange = audioDuration !== null && (audioDuration < 3 || audioDuration > 60);

    const submit = async () => {
        if (saving) return;
        if (!name.trim() || (!fishVoice && !elevenVoice && !audioFile)) {
            setError(t('error_name_and_audio'));
            return;
        }
        if (!fishVoice && !elevenVoice && audioOutOfRange) {
            setError(t('error_audio_out_of_range'));
            return;
        }
        if (!rightsConfirmed) {
            // Mesmo aceite legal do Clonar Voz / Nova Local (chave compartilhada
            // clone_voice.rights_confirm) — obrigatório para cadastrar a voz.
            setError(t('rights_confirm_required'));
            return;
        }

        setSaving(true);
        setError(null);

        try {
            const formData = new FormData();
            formData.append('name', name.trim());
            if (fishVoice) {
                formData.append('fish_voice_id', fishVoice._id);
            } else if (elevenVoice) {
                formData.append('voice_id', String(elevenVoice.id));
            } else if (audioFile) {
                formData.append('reference_audio', audioFile);
            }
            if (avatarBlob) {
                formData.append('avatar', new File([avatarBlob], 'avatar.jpg', {type: 'image/jpeg'}));
            }

            const routeName = fishVoice
                ? 'referenceVoices.fromFish'
                : elevenVoice
                    ? 'referenceVoices.fromElevenLabs'
                    : 'referenceVoices.store';
            const {data} = await axios.post(route(routeName), formData, {
                headers: {'Content-Type': 'multipart/form-data'},
            });

            if (data.ok) {
                onCreated(data.voice as ReferenceVoiceOption);
            } else {
                setError(String(data.message ?? t('save_failed')));
            }
        } catch (requestError) {
            const response = (requestError as {response?: {data?: {errors?: Record<string, string[]>; message?: string}}})?.response?.data;
            const firstError = response?.errors
                ? Object.values(response.errors)[0]?.[0]
                : undefined;
            setError(firstError ?? response?.message ?? t('save_failed'));
        } finally {
            setSaving(false);
        }
    };

    const tabs: {id: SourceTab; label: string}[] = [
        ...(flags?.fish === false ? [] : [{id: 'fish' as SourceTab, label: t('tab_fish')}]),
        {id: 'design', label: t('tab_design')},
        ...(flags?.elevenlabs ? [{id: 'elevenlabs' as SourceTab, label: t('tab_elevenlabs')}] : []),
    ];

    const elevenFiltered = elevenVoices.filter((voice) =>
        voice.name.toLowerCase().includes(elevenFilter.trim().toLowerCase()),
    );

    return (
        <Modal show={show} onClose={onClose} maxWidth="full" dark style={{width: '75vw'}}>
            <div className="p-6" style={{height: '75vh', display: 'flex', flexDirection: 'column'}}>
                <h3 className="flex items-center gap-2 text-base font-semibold text-white">
                    <Plus size={18} className="text-sky-400"/>
                    {t('add_modal_title')}
                </h3>

                <div className="mt-4 grid min-h-0 flex-1 grid-cols-1 gap-6 lg:grid-cols-2">
                    {/* Coluna esquerda: cadastro */}
                    <div className="min-h-0 space-y-4 overflow-y-auto pr-1">
                        <label className="block">
                            <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">{t('name_label')}</span>
                            <input
                                type="text"
                                value={name}
                                onChange={(e) => {
                                    setName(e.target.value);
                                    setNameTouched(true);
                                }}
                                autoFocus
                                className="w-full rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                                placeholder={t('name_placeholder')}
                            />
                        </label>

                        {fishVoice ? (
                            <div className="rounded-xl border border-sky-500/30 bg-sky-500/5 p-3">
                                <span className="mb-2 flex items-center gap-1.5 text-[11px] font-medium uppercase tracking-wide text-sky-300">
                                    <CloudDownload size={12}/>
                                    {t('fish_selected')}
                                </span>
                                <div className="flex items-center gap-3">
                                    {fishVoice.cover_image ? (
                                        <img
                                            src={/^https?:\/\//.test(fishVoice.cover_image)
                                                ? fishVoice.cover_image
                                                : `https://public-platform.r2.fish.audio/${fishVoice.cover_image}`}
                                            alt={fishVoice.title}
                                            className="h-10 w-10 rounded-full object-cover ring-2 ring-sky-400"
                                        />
                                    ) : (
                                        <span className="flex h-10 w-10 items-center justify-center rounded-full bg-sky-500/20 text-sky-300 ring-2 ring-sky-400">
                                            <UserRound size={16}/>
                                        </span>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-white">{fishVoice.title}</span>
                                        <span className="block text-xs text-gray-500">
                                            {t('fish_sample_download_note')}
                                        </span>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setFishVoice(null)}
                                        className="rounded-full p-1.5 text-gray-400 transition hover:bg-white/10 hover:text-white"
                                        title={t('switch_to_upload')}
                                    >
                                        <X size={14}/>
                                    </button>
                                </div>
                            </div>
                        ) : elevenVoice ? (
                            <div className="rounded-xl border border-sky-500/30 bg-sky-500/5 p-3">
                                <span className="mb-2 flex items-center gap-1.5 text-[11px] font-medium uppercase tracking-wide text-sky-300">
                                    <CloudDownload size={12}/>
                                    {t('eleven_selected')}
                                </span>
                                <div className="flex items-center gap-3">
                                    <span className="flex h-10 w-10 items-center justify-center rounded-full bg-sky-500/20 text-sky-300 ring-2 ring-sky-400">
                                        <UserRound size={16}/>
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-white">{elevenVoice.name}</span>
                                        <span className="block text-xs text-gray-500">
                                            {t('eleven_preview_download_note')}
                                        </span>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setElevenVoice(null)}
                                        className="rounded-full p-1.5 text-gray-400 transition hover:bg-white/10 hover:text-white"
                                        title={t('switch_to_upload')}
                                    >
                                        <X size={14}/>
                                    </button>
                                </div>
                            </div>
                        ) : (
                            <div>
                                <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                    {t('audio_label')}
                                </span>
                                <input
                                    ref={audioInputRef}
                                    type="file"
                                    accept="audio/*"
                                    className="hidden"
                                    onChange={(e) => setAudioFile(e.target.files?.[0] ?? null)}
                                />
                                <div className="flex items-stretch gap-2">
                                    <button
                                        type="button"
                                        onClick={() => audioInputRef.current?.click()}
                                        className={`flex w-full flex-1 items-center gap-2 rounded-md border px-3 py-2 text-left text-sm transition ${
                                            audioFile
                                                ? 'border-emerald-500/40 bg-emerald-500/5 text-emerald-300'
                                                : 'border-dashed border-gray-600 text-gray-400 hover:border-sky-400 hover:text-sky-400'
                                        }`}
                                    >
                                        <Music size={14}/>
                                        {audioFile ? audioFile.name : t('choose_audio_file')}
                                    </button>
                                    {/* Gravar a própria voz (até 2 min) → vira
                                        o áudio de referência (descarta a voz
                                        escolhida nas abas, mesmo fluxo do
                                        "Criar Voz") */}
                                    <VoiceRecorderButton
                                        onRecorded={(file) => {
                                            setFishVoice(null);
                                            setElevenVoice(null);
                                            setAudioFile(file);
                                        }}
                                    />
                                </div>

                                {audioFile && audioUrl && (
                                    <div className="mt-2 space-y-1.5 rounded-md border border-white/10 bg-gray-900/50 p-2.5">
                                        <span className={`flex items-center gap-1.5 text-xs font-medium ${
                                            audioOutOfRange ? 'text-red-400' : 'text-gray-300'
                                        }`}>
                                            <Clock3 size={12}/>
                                            {audioDuration === null
                                                ? t('reading_duration')
                                                : t('duration', {duration: formatDuration(audioDuration)})}
                                            {audioDuration !== null && !audioOutOfRange && (
                                                <span className="text-emerald-400">{t('in_range')}</span>
                                            )}
                                        </span>
                                        <audio
                                            controls
                                            preload="metadata"
                                            src={audioUrl}
                                            onLoadedMetadata={(e) => setAudioDuration(e.currentTarget.duration)}
                                            className="h-8 w-full"
                                        />
                                        {audioOutOfRange && (
                                            <span className="block text-xs text-red-400">
                                                {t('out_of_range_hint')}
                                            </span>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Avatar: sempre passa pelo recorte 200×200 JPG 75% */}
                        <div>
                            <span className="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('avatar_label')}
                            </span>
                            {/* Input SEMPRE montado: o "Trocar" do avatar definido
                                só funciona se o ref existir em qualquer ramo */}
                            <input
                                ref={avatarInputRef}
                                type="file"
                                accept="image/*"
                                className="hidden"
                                onChange={(e) => avatarPicked(e.target.files?.[0] ?? null)}
                            />
                            {cropFile ? (
                                <AvatarCropper
                                    file={cropFile}
                                    onCancel={() => setCropFile(null)}
                                    onCropped={(blob) => {
                                        setAvatarBlob(blob);
                                        resetPreview(URL.createObjectURL(blob));
                                        setCropFile(null);
                                    }}
                                />
                            ) : avatarPreview ? (
                                <div className="flex items-center gap-3 rounded-md border border-emerald-500/40 bg-emerald-500/5 px-3 py-2">
                                    <img src={avatarPreview} alt={t('cropped_avatar_alt')} className="h-10 w-10 rounded-full object-cover"/>
                                    <span className="flex-1 text-xs text-emerald-300">{t('crop_ready')}</span>
                                    <button
                                        type="button"
                                        onClick={() => avatarInputRef.current?.click()}
                                        className="rounded-md px-2 py-1 text-xs text-gray-300 transition hover:bg-white/10"
                                    >
                                        {t('change')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setAvatarBlob(null);
                                            resetPreview(null);
                                        }}
                                        className="rounded-md p-1.5 text-gray-400 transition hover:bg-white/10 hover:text-white"
                                        title={t('remove_avatar')}
                                    >
                                        <Trash2 size={13}/>
                                    </button>
                                </div>
                            ) : (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => avatarInputRef.current?.click()}
                                        className="flex w-full items-center gap-2 rounded-md border border-dashed border-gray-600 px-3 py-2 text-left text-sm text-gray-400 transition hover:border-sky-400 hover:text-sky-400"
                                    >
                                        <ImageIcon size={14}/>
                                        {t('choose_image_and_crop')}
                                    </button>
                                </>
                            )}
                        </div>
                    </div>

                    {/* Coluna direita: ABAS de vozes (Fish | Criar Voz | ElevenLabs) */}
                    <div className="flex min-h-0 flex-col border-l border-white/10 pl-6">
                        <div className="mb-3 flex gap-1 rounded-lg border border-white/10 bg-gray-900/70 p-1">
                            {tabs.map((item) => (
                                <button
                                    key={item.id}
                                    type="button"
                                    onClick={() => setTab(item.id)}
                                    className={`flex-1 truncate rounded-md px-3 py-1.5 text-xs font-medium transition ${
                                        tab === item.id
                                            ? 'bg-sky-500 text-gray-950'
                                            : 'text-gray-400 hover:bg-white/5 hover:text-white'
                                    }`}
                                >
                                    {item.label}
                                </button>
                            ))}
                        </div>

                        {tab === 'fish' && (
                            <>
                                <p className="mb-2 text-xs text-gray-500">
                                    {t('fish_tab_hint')}
                                </p>

                                <div className="relative mb-3">
                                    <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"/>
                                    <input
                                        type="text"
                                        value={fishQuery}
                                        onChange={(e) => setFishQuery(e.target.value)}
                                        placeholder={t('fish_search_placeholder')}
                                        autoComplete="off"
                                        className="w-full rounded-md border border-white/10 bg-gray-900 py-2 pl-9 pr-3 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                                    />
                                    {fishLoading && (
                                        <Loader2 size={14} className="absolute right-3 top-1/2 -translate-y-1/2 animate-spin text-gray-500"/>
                                    )}
                                </div>

                                <div className="min-h-0 flex-1 overflow-y-auto pr-1">
                                    {fishError ? (
                                        <p className="py-8 text-center text-sm text-red-400">{fishError}</p>
                                    ) : fishItems.length === 0 && !fishLoading ? (
                                        <p className="py-8 text-center text-sm text-gray-500">
                                            {t('fish_no_results')}
                                        </p>
                                    ) : (
                                        <div className="grid grid-cols-1 gap-2 xl:grid-cols-2">
                                            {fishItems.map((voice) => (
                                                <div key={voice._id} className="relative">
                                                    <VoiceCard
                                                        voice={voice}
                                                        isPlaying={playingId === voice._id}
                                                        onTogglePlay={(id) => {
                                                            const target = fishItems.find((item) => item._id === id);
                                                            if (target) togglePlay(target);
                                                        }}
                                                        selected={fishVoice?._id === voice._id}
                                                        onSelect={() => selectFishVoice(voice)}
                                                    />
                                                    {fishVoice?._id === voice._id && (
                                                        <span className="absolute -top-1.5 -right-1.5 flex h-5 w-5 items-center justify-center rounded-full bg-sky-500 text-gray-950">
                                                            <CheckCircle2 size={12}/>
                                                        </span>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            </>
                        )}

                        {tab === 'design' && (
                            <div className="min-h-0 flex-1 overflow-y-auto pr-1">
                                <p className="mb-3 text-xs text-gray-500">
                                    {t('design_tab_hint')}
                                </p>
                                <VoiceDesignPanel compact onUseAsReference={useGeneratedAudio}/>
                            </div>
                        )}

                        {tab === 'elevenlabs' && (
                            <>
                                <p className="mb-2 text-xs text-gray-500">
                                    {t('eleven_tab_hint')}
                                </p>

                                <div className="relative mb-3">
                                    <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-500"/>
                                    <input
                                        type="text"
                                        value={elevenFilter}
                                        onChange={(e) => setElevenFilter(e.target.value)}
                                        placeholder={t('filter_by_name')}
                                        autoComplete="off"
                                        className="w-full rounded-md border border-white/10 bg-gray-900 py-2 pl-9 pr-3 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                                    />
                                </div>

                                <div className="min-h-0 flex-1 space-y-1 overflow-y-auto pr-1">
                                    {elevenError ? (
                                        <p className="py-8 text-center text-sm text-red-400">{elevenError}</p>
                                    ) : elevenLoading ? (
                                        <p className="flex items-center justify-center gap-2 py-8 text-sm text-gray-500">
                                            <Loader2 size={14} className="animate-spin"/>
                                            {t('loading_voices')}
                                        </p>
                                    ) : elevenFiltered.length === 0 ? (
                                        <p className="py-8 text-center text-sm text-gray-500">
                                            {t('eleven_no_voices')}
                                        </p>
                                    ) : (
                                        elevenFiltered.map((voice) => (
                                            <button
                                                key={voice.id}
                                                type="button"
                                                onClick={() => selectElevenVoice(voice)}
                                                className={`flex w-full items-center gap-2.5 rounded-md border px-3 py-2 text-left transition ${
                                                    elevenVoice?.id === voice.id
                                                        ? 'border-sky-500/40 bg-sky-500/10'
                                                        : 'border-white/10 hover:bg-white/5'
                                                }`}
                                            >
                                                <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-sky-500/20 text-xs font-semibold text-sky-400">
                                                    {voice.name.slice(0, 1).toUpperCase()}
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate text-sm text-gray-200">{voice.name}</span>
                                                    {voice.category && (
                                                        <span className="block text-[10px] uppercase tracking-wide text-gray-600">
                                                            {voice.category}
                                                        </span>
                                                    )}
                                                </span>
                                                {voice.preview_url && (
                                                    <span
                                                        className="text-gray-400"
                                                        title={t('listen_preview')}
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            toggleElevenPlay(voice);
                                                        }}
                                                    >
                                                        {playingElevenId === voice.id ? '❚❚' : <Play size={13}/>}
                                                    </span>
                                                )}
                                                {elevenVoice?.id === voice.id && (
                                                    <span className="flex h-5 w-5 items-center justify-center rounded-full bg-sky-500 text-gray-950">
                                                        <CheckCircle2 size={12}/>
                                                    </span>
                                                )}
                                            </button>
                                        ))
                                    )}
                                </div>
                            </>
                        )}
                    </div>
                </div>

                {error && (
                    <p className="mt-3 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-300">
                        {error}
                    </p>
                )}

                {/* Aceite legal de direitos — mesma mensagem/chave do Clonar Voz
                    e da Nova Voz Local (clone_voice.rights_confirm) */}
                <label className="flex shrink-0 items-start gap-2.5 rounded-md border border-amber-500/30 bg-amber-500/5 px-3 py-2.5 text-xs text-gray-300">
                    <input
                        type="checkbox"
                        checked={rightsConfirmed}
                        onChange={(e) => setRightsConfirmed(e.target.checked)}
                        className="mt-0.5 rounded border-gray-600 bg-gray-800 text-sky-500"
                    />
                    <span>{tRoot('clone_voice.rights_confirm')}</span>
                </label>

                <div className="mt-4 flex shrink-0 justify-end gap-2 border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                    >
                        {t('cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={() => void submit()}
                        disabled={saving}
                        className="inline-flex items-center gap-2 rounded-md bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {saving && <Loader2 size={14} className="animate-spin"/>}
                        {t('save_and_use')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
