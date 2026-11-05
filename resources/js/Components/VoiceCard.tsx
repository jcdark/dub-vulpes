import { Download, EllipsisVertical, FileAudio, Pause, Pencil, Play, Share2, Trash2, UploadCloud, UserPlus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import axios from 'axios';
import EditVoiceModal from '@/Components/EditVoiceModal';
import GenerateReferenceModal, { type ReferenceSource } from '@/Components/GenerateReferenceModal';
import LocalVoiceEditModal from '@/Components/LocalVoiceEditModal';
import { flagCountry } from '@/Components/LanguageSelect';
import { appAlert, appConfirm } from '@/Components/Dialog';
import type { FishVoice } from '@/Pages/Voices/Index';

const COVER_BASE_URL = 'https://public-platform.r2.fish.audio/';

/** Ordem fixa dos badges de motor no card (✓ quando a voz gera nele). */
const ENGINE_BADGES: { id: string; label: string }[] = [
    { id: 'fish', label: 'Fish' },
    { id: 'elevenlabs', label: 'ElevenLabs' },
    { id: 'chatterbox', label: 'Chatterbox' },
    { id: 'qwen3', label: 'Qwen3' },
    { id: 'omnivoice', label: 'OmniVoice' },
    { id: 'fish_speech_v1', label: 'FS V1' },
    { id: 'fish_speech_v2', label: 'FS V2' },
];

function coverUrl(coverImage?: string): string | null {
    if (!coverImage) return null;
    if (/^https?:\/\//.test(coverImage)) return coverImage;
    return COVER_BASE_URL + coverImage;
}

function sampleUrl(voice: FishVoice): string | null {
    const sample = voice.samples?.[0];
    if (!sample) return null;
    if (sample.audio) return sample.audio;
    if (sample.task_id) return `https://platform.r2.fish.audio/task/${sample.task_id}.mp3`;
    return null;
}

function formatDate(date: string): string {
    return new Date(date).toLocaleDateString('pt-BR', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}

interface Props {
    voice: FishVoice;
    isPlaying: boolean;
    onTogglePlay: (id: string) => void;
    /** Presente apenas em contexto de seleção (ex.: modal de voz de referência). */
    selected?: boolean;
    onSelect?: () => void;
    /** Voz do próprio usuário (catálogo self ou voz local): habilita Editar/Excluir. */
    mine?: boolean;
    /** Ids de engines em que a voz gera áudio (badges). Padrão: só Fish. */
    engines?: string[];
    /** Voz canônica local (tabela voices): edição/exclusão são locais. */
    local?: {
        id: number;
        language: string | null;
        exampleText: string | null;
        capabilities: { fish: boolean; local: boolean; sts: boolean };
        referenceAudioPath: string | null;
    };
    /** Fonte do áudio p/ "Gerar voz de referência". Padrão: catálogo Fish. */
    referenceSource?: ReferenceSource;
    /** Áudio disponível mesmo sem amostra no card (busca sob demanda). */
    audioAvailable?: boolean;
    /** Download sob responsabilidade do pai (resolução lazy do áudio). */
    onDownloadAudio?: () => void;
}

export default function VoiceCard({
    voice,
    isPlaying,
    onTogglePlay,
    selected = false,
    onSelect,
    mine = false,
    engines,
    local,
    referenceSource,
    audioAvailable,
    onDownloadAudio,
}: Props) {
    const { t } = useTranslation();
    const url = sampleUrl(voice);
    const cover = coverUrl(voice.cover_image);
    const flag = voice.languages?.[0] ? flagCountry(voice.languages[0]) : null;
    const [copied, setCopied] = useState<string | null>(null);
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const [menu, setMenu] = useState<{ x: number; y: number } | null>(null);
    const menuRef = useRef<HTMLDivElement>(null);
    const [editing, setEditing] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [referenceOpen, setReferenceOpen] = useState(false);
    const [enablingFish, setEnablingFish] = useState(false);
    const [makingLocal, setMakingLocal] = useState(false);

    // Catálogo Fish Audio = sempre fish; vozes locais informam as engines
    const availableEngines = engines ?? ['fish'];
    // Exibe apenas as engines que a voz comporta (não as ausentes)
    const supportedBadges = ENGINE_BADGES.filter((engine) => availableEngines.includes(engine.id));
    // "Gerar voz de referência": de onde baixar o áudio da nova referência
    const reference: ReferenceSource = referenceSource ?? { kind: 'fish', fishVoiceId: voice._id };
    // Play/download habilitados com amostra direta ou áudio lazy (pai resolve)
    const hasAudio = url !== null || audioAvailable === true;

    useEffect(() => () => {
        if (timer.current) clearTimeout(timer.current);
    }, []);

    const copyWithFeedback = (text: string, key: string) => {
        navigator.clipboard?.writeText(text);
        setCopied(key);
        if (timer.current) clearTimeout(timer.current);
        timer.current = setTimeout(() => setCopied(null), 1500);
    };

    const shareLink = `https://fish.audio/e/${voice._id}`;

    useEffect(() => {
        if (!menu) return;
        // Captura no window: roda antes dos handlers dos elementos, então
        // stopPropagation dos cards/botões não impede o fechamento; mousedown
        // cobre clique esquerdo, contextmenu cobre botão direito em outro card
        const onOutside = (e: MouseEvent) => {
            if (menuRef.current?.contains(e.target as Node)) return;
            setMenu(null);
        };
        window.addEventListener('mousedown', onOutside, true);
        window.addEventListener('contextmenu', onOutside, true);
        window.addEventListener('scroll', onOutside, true);
        window.addEventListener('resize', onOutside);
        return () => {
            window.removeEventListener('mousedown', onOutside, true);
            window.removeEventListener('contextmenu', onOutside, true);
            window.removeEventListener('scroll', onOutside, true);
            window.removeEventListener('resize', onOutside);
        };
    }, [menu]);

    const openContextMenu = (e: React.MouseEvent) => {
        e.preventDefault();
        setMenu({ x: e.clientX, y: e.clientY });
    };

    const handleEdit = () => {
        setMenu(null);
        setEditing(true);
    };

    const handleDelete = async () => {
        setMenu(null);
        const confirmed = await appConfirm(
            t('voice_card.delete_confirm', {name: voice.title}),
            {danger: true, confirmLabel: t('voice_card.delete_confirm_button')},
        );
        if (!confirmed) return;
        setDeleting(true);
        try {
            // axios (não fetch puro): leva o token XSRF da sessão no DELETE;
            // voz local exclui o registro no banco, do catálogo exclui na API
            await axios.delete(
                route(local ? 'voices.destroyLocal' : 'voices.destroy', local ? local.id : voice._id),
                { headers: { Accept: 'application/json' } },
            );
            window.location.reload();
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message
                : undefined;
            await appAlert(message ?? t('voice_card.server_error'), {danger: true});
        } finally {
            setDeleting(false);
        }
    };

    // Habilita uma voz local no Fish Audio (envia o clipe de referência)
    const handleEnableFish = async () => {
        if (!local || enablingFish) return;
        setMenu(null);
        setEnablingFish(true);
        try {
            const { data } = await axios.post(
                route('voices.enableFish', local.id),
                {},
                { headers: { Accept: 'application/json' } },
            );
            await appAlert(data?.message ?? t('voice_card.enable_fish_done'), {success: true});
            window.location.reload();
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message
                : undefined;
            await appAlert(message ?? t('voice_card.server_error'), {danger: true});
        } finally {
            setEnablingFish(false);
        }
    };

    // "Tornar voz local" (regra do dono): voz online → clipe de referência
    // local, habilitando-a nos motores locais (Chatterbox, Drama-3, ...).
    // Voz canônica existente: preenche o path dela; card do catálogo Fish:
    // adota a voz para o usuário e baixa a amostra do catálogo
    const handleMakeLocal = async () => {
        if (makingLocal) return;
        setMenu(null);
        setMakingLocal(true);
        try {
            const { data } = await axios.post(
                local
                    ? route('voices.makeLocal', local.id)
                    : route('voices.makeLocalFromCatalog'),
                local ? {} : { fish_voice_id: voice._id },
                { headers: { Accept: 'application/json' } },
            );
            await appAlert(data?.message ?? t('voice_card.make_local_done'), {success: true});
            window.location.reload();
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? error.response?.data?.message
                : undefined;
            await appAlert(message ?? t('voice_card.server_error'), {danger: true});
        } finally {
            setMakingLocal(false);
        }
    };

    // Voz pode ser tornada local: canônica com Fish e sem clipe local, ou
    // card do catálogo Fish (fora de contexto de seleção de referência)
    const canMakeLocal = local
        ? Boolean(local.capabilities.fish) && !local.referenceAudioPath
        : !onSelect && availableEngines.includes('fish');

    const downloadSample = async () => {
        // Pais com áudio lazy (ex.: voz fish sem amostra local) resolvem sozinhos
        if (onDownloadAudio) {
            onDownloadAudio();
            return;
        }
        if (!url) return;
        try {
            const response = await fetch(
                route('voices.sample.download', {
                    url,
                    name: voice.title || voice._id,
                    t: Date.now(),
                }),
            );
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const blob = await response.blob();
            const blobUrl = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = blobUrl;
            link.download = `${(voice.title || voice._id).replace(/[\\/:*?"<>|]/g, '')}.mp3`;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(blobUrl);
        } catch {
            window.location.href = url;
        }
    };

    return (
        <div
            id={'card-voice-card'}
            onContextMenu={openContextMenu}
            onClick={onSelect}
            className={`group relative flex items-start gap-3 rounded-2xl border border-transparent bg-gray-900/50 px-3.5 py-3 transition-colors hover:border-white/10 hover:bg-white/5 ${
                onSelect ? 'cursor-pointer' : ''
            } ${selected ? 'ring-2 ring-sky-400' : ''}`}>
            <div className="relative h-12 w-12 shrink-0">
                {cover ? (
                    <img
                        src={cover}
                        alt={voice.title}
                        className="h-full w-full rounded-full object-cover"
                    />
                ) : (
                    <span className="flex h-full w-full items-center justify-center rounded-full bg-sky-500/20 text-sm font-semibold text-sky-400">
                        {voice.title.slice(0, 1).toUpperCase()}
                    </span>
                )}
                {url || audioAvailable ? (
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            onTogglePlay(voice._id);
                        }}
                        className="absolute inset-0 flex items-center justify-center rounded-full bg-black/40 text-white transition-opacity focus:outline-none"
                        aria-label={isPlaying ? 'Pausar amostra' : 'Tocar amostra'}
                    >
                        {isPlaying ? <Pause size={14} /> : <Play size={14} className="ml-0.5" />}
                    </button>
                ) : null}
            </div>

            <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                <div className="flex items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <span className="name-of-voice-cloned min-w-0 truncate text-left text-sm font-medium text-white">
                            {voice.title}
                        </span>
                        {flag ? (
                            <span
                                className="flex shrink-0 items-center"
                                title={voice.languages?.[0]}
                            >
                                <img
                                    src={`https://flagcdn.com/w20/${flag.toLowerCase()}.png`}
                                    alt={flag}
                                    width={16}
                                    height={12}
                                    className="rounded-[2px] object-contain"
                                />
                            </span>
                        ) : voice.languages?.[0] ? (
                            <span
                                className="shrink-0 rounded bg-white/10 px-1 py-0.5 text-[10px] font-medium uppercase leading-none text-gray-300"
                                title={voice.languages[0]}
                            >
                                {voice.languages[0]}
                            </span>
                        ) : null}
                    </div>
                    <span className="shrink-0 text-xs text-gray-500">{formatDate(voice.created_at)}</span>
                </div>

                <p className="truncate text-xs text-gray-500">
                    {voice.description || voice.author?.nickname || '\u00A0'}
                </p>

                {/* Motores que a voz suporta (esquerda) + download (direita),
                    na mesma linha */}
                <div className="flex items-center justify-between gap-2">
                    <div className="flex min-w-0 flex-wrap gap-1.5 text-[11px]">
                        {supportedBadges.map((engine) => (
                            <span
                                key={engine.id}
                                className="rounded-full bg-sky-500/15 px-2 py-0.5 text-sky-400"
                            >
                                {engine.label} ✓
                            </span>
                        ))}
                    </div>
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            void downloadSample();
                        }}
                        disabled={!hasAudio}
                        className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-gray-300 transition hover:bg-white/10 focus:outline-none disabled:cursor-not-allowed disabled:opacity-40"
                        title={t('voice_card.download_sample')}
                    >
                        <Download size={14} />
                    </button>
                </div>
            </div>

            {menu && createPortal(
                // Portal para o body: dentro de dialogs (Modal.jsx) o
                // position:fixed herdaria o containing block do transform
                // do painel e o menu apareceria longe do cursor
                <div
                    ref={menuRef}
                    className="fixed z-[60] w-44 overflow-hidden rounded-md border border-white/10 bg-gray-900 py-1 shadow-lg"
                    style={{
                        left: Math.min(menu.x, window.innerWidth - 190),
                        top: Math.min(menu.y, window.innerHeight - 130),
                    }}
                    onClick={(e) => e.stopPropagation()}
                >
                    {mine && (
                        <button
                            type="button"
                            onClick={handleEdit}
                            className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-gray-300 transition hover:bg-white/10 hover:text-white"
                        >
                            <Pencil size={14} />
                            Editar
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => {
                            setMenu(null);
                            setReferenceOpen(true);
                        }}
                        className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-emerald-400 transition hover:bg-emerald-500/10"
                    >
                        <UserPlus size={14} />
                        {t('voice_card.generate_reference')}
                    </button>
                    {local && local.capabilities.local && !local.capabilities.fish && local.referenceAudioPath && (
                        <button
                            type="button"
                            onClick={handleEnableFish}
                            disabled={enablingFish}
                            className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-sky-400 transition hover:bg-sky-500/10 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            <UploadCloud size={14} />
                            {enablingFish ? t('voices.enabling') : t('voice_card.enable_fish')}
                        </button>
                    )}
                    {canMakeLocal && (
                        <button
                            type="button"
                            onClick={handleMakeLocal}
                            disabled={makingLocal}
                            className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-sky-400 transition hover:bg-sky-500/10 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            <Download size={14} />
                            {makingLocal ? t('voices.enabling') : t('voice_card.make_local')}
                        </button>
                    )}
                    {mine && (
                        <button
                            type="button"
                            onClick={handleDelete}
                            disabled={deleting}
                            className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-red-400 transition hover:bg-red-500/10 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            <Trash2 size={14} />
                            {deleting ? 'Excluindo...' : 'Excluir'}
                        </button>
                    )}
                </div>,
                document.body,
            )}

            {editing && (local ? (
                <LocalVoiceEditModal
                    voice={{
                        id: local.id,
                        name: voice.title,
                        description: voice.description ?? null,
                        language: local.language,
                        exampleText: local.exampleText,
                        avatarUrl: cover,
                    }}
                    onClose={() => setEditing(false)}
                />
            ) : (
                <EditVoiceModal voice={voice} onClose={() => setEditing(false)} />
            ))}

            {referenceOpen && (
                <GenerateReferenceModal
                    show
                    onClose={() => setReferenceOpen(false)}
                    source={reference}
                    defaultTitle={voice.title}
                    defaultLanguage={voice.languages?.[0] ?? ''}
                    sampleUrl={url}
                    avatarUrl={cover}
                />
            )}
        </div>
    );
}
