import type { DraggableAttributes } from '@dnd-kit/core';
import { TrackData } from '@/Components/Editor/Timeline';
import { AudioLines, Captions, Eye, EyeOff, Mic, MicOff, Speaker, VolumeX } from 'lucide-react';
import {
    KeyboardEvent as ReactKeyboardEvent,
    useEffect,
    useRef,
    useState,
} from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import i18n from '@/i18n';

interface TrackHeaderProps {
    track: TrackData;
    voiceName?: string;
    voiceAvatar?: string | null;
    onRename: (trackId: number, name: string) => void;
    onVolumeChange: (trackId: number, volume: number) => void;
    onToggleMute: (track: TrackData) => void;
    onChooseVoice: (trackId: number) => void;
    /** Estratégia TTS+STS ativa: botão direito no cabeçalho abre a voz de referência. */
    onOpenReferenceVoice?: (trackId: number) => void;
    /** Estratégia Apenas TTS: selo de voz de referência aparece em cinza. */
    stsDisabled?: boolean;
    dragAttributes?: DraggableAttributes;
    dragListeners?: Record<string, unknown>;
}

export default function TrackHeader({
    track,
    voiceName,
    voiceAvatar,
    onRename,
    onVolumeChange,
    onToggleMute,
    onChooseVoice,
    onOpenReferenceVoice,
    stsDisabled = false,
    dragAttributes,
    dragListeners,
}: TrackHeaderProps) {
    const { t } = useTranslation('translation', {keyPrefix: 'track_header'});
    const [editing, setEditing] = useState(false);
    const [draftName, setDraftName] = useState(track.name);
    const [volumeOpen, setVolumeOpen] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);
    const volumeTimeout = useRef<number>(0);
    const volumeAnchorRef = useRef<HTMLDivElement>(null);
    const [volumePos, setVolumePos] = useState<{ top: number; left: number } | null>(null);

    const isSubtitle = track.type === 'subtitle';
    const isAudio = track.type === 'audio';

    // Sincroniza o nome externo (ex: após autosave recarregar props)
    useEffect(() => {
        if (!editing) setDraftName(track.name);
    }, [track.name, editing]);

    useEffect(() => {
        if (editing) {
            inputRef.current?.focus();
            inputRef.current?.select();
        }
    }, [editing]);

    const commit = () => {
        const trimmed = draftName.trim();
        if (trimmed !== '' && trimmed !== track.name) {
            onRename(track.id, trimmed);
        } else {
            setDraftName(track.name);
        }
        setEditing(false);
    };

    const handleKeyDown = (e: ReactKeyboardEvent) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            commit();
        }
        if (e.key === 'Escape') {
            setDraftName(track.name);
            setEditing(false);
        }
    };

    // Slider fica aberto no hover; fecha com delay ao sair
    const openVolume = () => {
        window.clearTimeout(volumeTimeout.current);
        setVolumeOpen(true);
    };
    const scheduleCloseVolume = () => {
        volumeTimeout.current = window.setTimeout(
            () => setVolumeOpen(false),
            400,
        );
    };

    useEffect(() => {
        if (!volumeOpen || !volumeAnchorRef.current) return;
        const rect = volumeAnchorRef.current.getBoundingClientRect();
        setVolumePos({
            top: rect.top - 158, // acima do botão (150 altura + 8 margem)
            left: rect.right - 50,
        });
    }, [volumeOpen]);

    return (
        <div
            {...dragAttributes}
            {...dragListeners}
            onContextMenu={(e) => {
                // Botão direito em faixa de áudio (estratégia TTS+STS): abre
                // o modal de voz de referência (timbre-alvo do STS da track)
                if (isAudio && onOpenReferenceVoice) {
                    e.preventDefault();
                    onOpenReferenceVoice(track.id);
                }
            }}
            style={{ textAlign: 'left' }}
            className="definitions-track-details flex w-full min-w-[225px] min-h-[57px] shrink-0 cursor-grab touch-none select-none items-center justify-start gap-1.5 border-r border-white/10 bg-gray-900 px-2 py-2 active:cursor-grabbing"
            title={
                isAudio && onOpenReferenceVoice
                    ? t('header.drag_reorder_sts')
                    : t('header.drag_reorder')
            }
        >
            {/* Avatar da voz (faixas de áudio) + voz de referência sobreposta */}
            {isAudio && (
                <div className="relative mr-1.5 flex shrink-0 items-center self-center">
                    <button
                        onClick={(e) => {
                            e.stopPropagation();
                            onChooseVoice(track.id);
                        }}
                        onPointerDown={(e) => e.stopPropagation()}
                        className={`relative flex h-6 w-6 shrink-0 items-center justify-center rounded-full transition ${
                            track.reference_voice ? 'opacity-80' : ''
                        } ${
                            voiceAvatar
                                ? 'overflow-hidden ring-1 ring-white/20 hover:ring-sky-400'
                                : 'border border-dashed border-gray-500 text-gray-400 hover:border-sky-400 hover:text-sky-400'
                        }`}
                        title={voiceName ? t('header.speaker', { name: voiceName }) : t('header.choose_speaker')}
                    >
                        {voiceAvatar ? (
                            <img src={voiceAvatar} alt={voiceName ?? t('header.speaker_alt')} className="h-full w-full object-cover" />
                        ) : (
                            <Mic size={11} />
                        )}
                        <span className="absolute -right-0.5 -top-0.5 flex h-3 w-3 items-center justify-center rounded-full bg-sky-500 text-[8px] font-bold leading-none text-gray-950">
                            +
                        </span>
                    </button>

                    {track.reference_voice && (
                        <button
                            onClick={(e) => {
                                e.stopPropagation();
                                if (stsDisabled) return;
                                onOpenReferenceVoice?.(track.id);
                            }}
                            onPointerDown={(e) => e.stopPropagation()}
                            className={`absolute -bottom-2 -right-2 z-10 flex h-5 w-5 items-center justify-center overflow-hidden rounded-full ring-2 transition ${
                                stsDisabled
                                    ? 'bg-gray-800 ring-gray-600 opacity-60 grayscale'
                                    : 'bg-gray-800 ring-sky-400 hover:ring-sky-300'
                            }`}
                            title={
                                stsDisabled
                                    ? i18n.t('track_header.header.reference_disabled')
                                    : t('header.reference_voice', { name: track.reference_voice.name })
                            }
                        >
                            {track.reference_voice.avatar_url ? (
                                <img
                                    src={track.reference_voice.avatar_url}
                                    alt={track.reference_voice.name}
                                    className="h-full w-full object-cover"
                                />
                            ) : (
                                <AudioLines size={11} className={stsDisabled ? 'text-gray-500' : 'text-sky-300'}/>
                            )}
                        </button>
                    )}
                </div>
            )}

            {/* Ícone de legenda */}
            {isSubtitle && (
                <span
                    className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-amber-500/15 text-amber-300"
                    title={t('header.subtitle_track')}
                >
                    <Captions size={18} />
                </span>
            )}

            {/* Nome editável */}
            {editing ? (
                <input
                    ref={inputRef}
                    type="text"
                    value={draftName}
                    onChange={(e) => setDraftName(e.target.value)}
                    onBlur={commit}
                    onKeyDown={handleKeyDown}
                    onClick={(e) => e.stopPropagation()}
                    onPointerDown={(e) => e.stopPropagation()}
                    className="min-w-0 flex-1 rounded border border-sky-400 bg-gray-800 px-1.5 py-0.5 text-xs font-medium text-white focus:outline-none"
                />
            ) : (
                <button
                    onClick={(e) => {
                        e.stopPropagation();
                        setEditing(true);
                    }}
                    onDoubleClick={(e) => e.stopPropagation()}
                    onPointerDown={(e) => e.stopPropagation()}
                    style={{ textAlign: 'left' }}
                    className="min-w-0 flex-1 truncate rounded px-1 py-0.5 text-left text-xs font-medium text-gray-300 transition hover:bg-white/5 hover:text-white"
                    title={t('header.rename_hint')}
                >
                    {track.name}
                </button>
            )}

            {/* Controle de volume (somente faixas de áudio) */}
            {!isSubtitle && (
                <div
                    ref={volumeAnchorRef}
                    className="relative flex items-center h-1"
                    onMouseEnter={openVolume}
                    onMouseLeave={scheduleCloseVolume}
                >
                    <button
                        onClick={(e) => {
                            e.stopPropagation();
                            setVolumeOpen((v) => !v);
                        }}
                        onPointerDown={(e) => e.stopPropagation()}
                        className={`flex h-6 w-6 items-center justify-center rounded transition hover:bg-white/5 ${
                            track.volume === 0 && !track.is_muted
                                ? 'text-gray-600'
                                : 'text-gray-500 hover:text-white'
                        }`}
                        title={t('volume.title', { value: Math.round(track.volume * 100) })}
                    >
                        <Speaker size={13} />
                    </button>

                    {volumeOpen && createPortal(
                        <div
                            style={{
                                height: 150,
                                width: 50,
                                position: 'fixed',
                                top: volumePos?.top ?? 0,
                                left: volumePos?.left ?? 0,
                                zIndex: 9999,
                            }}
                            className="flex flex-col items-center justify-between rounded-lg border border-white/10 bg-gray-800 px-2 py-3 shadow-2xl"
                            onMouseEnter={openVolume}
                            onMouseLeave={scheduleCloseVolume}
                            onClick={(e) => e.stopPropagation()}
                            onPointerDown={(e) => e.stopPropagation()}
                        >
                            <span className="text-[10px] tabular-nums text-gray-400">
                                {Math.round(track.volume * 100)}
                            </span>
                            <input
                                type="range"
                                min={0}
                                max={1}
                                step={0.01}
                                value={track.volume}
                                onChange={(e) =>
                                    onVolumeChange(
                                        track.id,
                                        Number(e.target.value),
                                    )
                                }
                                // Slider vertical
                                style={{ writingMode: 'vertical-lr', direction: 'rtl' }}
                                className="h-full w-1.5 cursor-pointer appearance-none rounded-full bg-gray-600 accent-sky-400"
                            />
                            <Speaker size={11} className="text-gray-500" />
                        </div>
                    , document.body)}
                </div>
            )}

            {/* Mute (somente faixas de áudio) */}
            {!isSubtitle && (
                <button
                    onClick={(e) => {
                        e.stopPropagation();
                        onToggleMute(track);
                    }}
                    onPointerDown={(e) => e.stopPropagation()}
                    className={`flex h-6 w-6 shrink-0 items-center justify-center rounded transition hover:bg-white/5 ${
                        track.is_muted
                            ? 'text-red-400'
                            : 'text-gray-500 hover:text-white'
                    }`}
                    title={track.is_muted ? t('header.unmute') : t('header.mute')}
                >
                    {track.is_muted ? (
                        <MicOff size={13} />
                    ) : (
                        <VolumeX size={13} className="opacity-40" />
                    )}
                </button>
            )}

            {/* Visibilidade da legenda (pedido do dono, 24/11/2026): o equivalente
            do mudo do áudio — oculta/mostra a legenda sobre o vídeo. Reusa o
            flag is_muted da faixa (sem migração); os clips continuam editáveis */}
            {isSubtitle && (
                <button
                    onClick={(e) => {
                        e.stopPropagation();
                        onToggleMute(track);
                    }}
                    onPointerDown={(e) => e.stopPropagation()}
                    className={`flex h-6 w-6 shrink-0 items-center justify-center rounded transition hover:bg-white/5 ${
                        track.is_muted
                            ? 'text-gray-600'
                            : 'text-amber-300 hover:text-amber-200'
                    }`}
                    title={track.is_muted ? t('header.show_subtitle') : t('header.hide_subtitle')}
                >
                    {track.is_muted ? <EyeOff size={13} /> : <Eye size={13} />}
                </button>
            )}
        </div>
    );
}
