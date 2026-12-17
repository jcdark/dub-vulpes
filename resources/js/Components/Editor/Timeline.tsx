import {
    DndContext,
    DragEndEvent,
    DragOverlay,
    DragStartEvent,
    PointerSensor,
    closestCenter,
    useSensor,
    useSensors,
} from '@dnd-kit/core';
import {
    SortableContext,
    arrayMove,
    useSortable,
    verticalListSortingStrategy,
} from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import ContextMenu, { ContextMenuItem } from '@/Components/Editor/ContextMenu';
import TrackHeader from '@/Components/Editor/TrackHeader';
import { getAudioPeaks } from '@/Components/Editor/waveform';
import {
    Captions,
    Download,
    Film,
    Music,
    Plus,
    Upload,
    Split,
    Mic,
    MicVocal,
    AudioLines,
    Piano,
    Layers,
    ListMusic,
    Minus,
    Trash2,
    UserRoundPlus,
    ListPlus,
    X,
} from 'lucide-react';
import {
    MouseEvent as ReactMouseEvent,
    PointerEvent as ReactPointerEvent,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react';
import { useTranslation } from 'react-i18next';
import { formatTimeWithMs, type ExportRange, type TimelineMarkerData } from '@/Components/Editor/editorTypes';

export interface TrackClipData {
    id: number;
    start_time: number;
    end_time: number;
    content: string | null;
    media_path: string | null;
    media_offset: number;
    voice_id: number | null;
    is_generated: boolean;
}

export interface ReferenceVoiceData {
    id: number;
    name: string;
    avatar_url: string | null;
    audio_url: string;
}

export interface TrackData {
    id: number;
    type: 'video' | 'audio' | 'subtitle';
    name: string;
    is_muted: boolean;
    volume: number;
    voice_id: number | null;
    reference_voice_id?: number | null;
    reference_voice?: ReferenceVoiceData | null;
    avatar: string | null;
    position: number;
    clips: TrackClipData[];
}

interface TimelineProps {
    tracks: TrackData[];
    /** Fim da timeline = fim do conteúdo + folga (arrastar/incluir mídia na
     * folga estende o projeto). */
    duration: number;
    /** Fim do CONTEÚDO (máx entre vídeo e último clip) — marca onde o
     * projeto acaba e a folga da régua começa (pedido do dono, 24/11/2026). */
    contentEnd?: number | null;
    currentTime: number;
    pixelsPerSecond: number;
    /** Estratégia híbrida TTS+STS ativa (habilita o menu "Converter com STS"). */
    hybridStsEnabled?: boolean;
    /** O capítulo tem vídeo? (avatar da voz de referência vem do frame do vídeo) */
    hasVideo?: boolean;
    onToggleMute: (track: TrackData) => void;
    onRename: (trackId: number, name: string) => void;
    onVolumeChange: (trackId: number, volume: number) => void;
    onAddTrack: (type: 'audio' | 'subtitle') => void;
    onReorderTracks: (orderedIds: number[]) => void;
    onMoveClip: (trackId: number, clipId: number, newStart: number) => void;
    onImportSubtitle: (trackId: number) => void;
    onImportAudio: (trackId: number) => void;
    /** Arquivo arrastado do sistema para a área de clips de uma faixa. */
    onDropFile?: (track: TrackData, file: File, dropTime: number) => void;
    onSplitStems: () => void;
    onSplitClipStems: (trackId: number, clipId: number, mode: 'vocal' | 'instrumental' | 'both') => void;
    onChooseVoice: (trackId: number) => void;
    /** Regenerar em lote todos os áudios gerados da faixa (menu de contexto). */
    onGenerateBatchVoice?: (trackId: number) => void;
    onOpenReferenceVoice?: (trackId: number) => void;
    onSeek: (time: number) => void;
    onMoveClipToTrack: (clipId: number, fromTrackId: number, toTrackId: number, newStart: number) => void;
    onUpdateClip: (trackId: number, clipId: number, payload: { content?: string; start_time?: number; end_time?: number }) => void;
    onResizeClip: (trackId: number, clipId: number, newStart: number, newEnd: number) => void;
    onGenerateClipAudio: (trackId: number, clipId: number) => void;
    onRegenerateClipAudio: (trackId: number, clipId: number) => void;
    onClipAudioHistory: (trackId: number, clipId: number) => void;
    onConvertClipVoice: (trackId: number, clipId: number) => void;
    /** Cria voz de referência a partir do áudio do clip (menu de contexto). */
    onGenerateReferenceVoice?: (trackId: number, clipId: number) => void;
    /** "+ voz de referência (Existente)": acrescenta o clip a uma voz de referência. */
    onAppendReferenceVoice?: (trackId: number, clipId: number) => void;
    onDeleteTrack: (trackId: number) => void;
    onExportSrt: (trackId: number) => void;
    onExportAudio: (trackId: number) => void;
    onCreateClip: (trackId: number, content: string, startTime: number) => void;
    selectedTrackId: number | null;
    onSelectTrack: (trackId: number | null) => void;
    selectedClipId: number | null;
    onSelectClip: (clipId: number | null, trackId: number | null) => void;
    onDeleteClip: (trackId: number, clipId: number) => void;
    voiceNames: Record<number, string>;
    voiceAvatars: Record<number, string>;
    /** Marcadores do capítulo (linha azul nomeada; pedido do dono, 20/11/2026). */
    markers?: TimelineMarkerData[];
    /** Cria marcador no tempo indicado (modal de nome abre no próprio Timeline). */
    onCreateMarker?: (time: number, name: string) => void;
    onDeleteMarker?: (id: number) => void;
    /** Trecho selecionado (inicial/final) — o único exportado. */
    exportRange?: ExportRange | null;
    /** Atualiza/limpa o trecho selecionado (null limpa). */
    onExportRangeChange?: (range: ExportRange | null) => void;
    /**
     * "Levar a timeline até este tempo" (lista de marcadores): cada nonce
     * dispara uma centralização da viewport no tempo indicado.
     */
    focusTime?: { time: number; nonce: number } | null;
}

const TYPE_CONFIG = {
    video: { icon: Film, color: 'bg-sky-500/70 border-sky-400', label: 'Vídeo' },
    audio: { icon: Music, color: 'bg-emerald-500/70 border-emerald-400', label: 'Áudio' },
    subtitle: { icon: Captions, color: 'bg-amber-500/70 border-amber-400', label: 'Legenda' },
} as const;

const TRACK_HEADER_WIDTH = 230;

/** Limites do zoom da timeline (px por segundo): 8 ≈ visão geral longa,
 * 300 ≈ precisão de milissegundos ao cortar. */
const PSS_MIN = 8;
const PSS_MAX = 300;

function formatTime(seconds: number): string {
    const m = Math.floor(seconds / 60);
    const s = Math.floor(seconds % 60);
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

function TimeRuler({ duration, pixelsPerSecond }: { duration: number; pixelsPerSecond: number }) {
    const majorStep = pixelsPerSecond >= 60 ? 1 : pixelsPerSecond >= 20 ? 5 : 15;
    const ticks: number[] = [];
    for (let t = 0; t <= duration; t += majorStep) ticks.push(t);
    // sub-ticks de 0.5s
    const subTicks: number[] = [];
    for (let t = 0; t <= duration; t += 0.5) {
        const isMajor = Math.abs(t / majorStep - Math.round(t / majorStep)) < 1e-6;
        if (!isMajor) subTicks.push(Math.round(t * 10) / 10);
    }

    return (
        <div id="timeline-ruler" className="relative h-8 select-none">
            {subTicks.map((t) => (
                <div
                    id={`timeline-ruler-subtick-${t.toString().replace('.', '-')}`}
                    key={`sub-${t}`}
                    className="absolute"
                    style={{
                        left: `${t * pixelsPerSecond}px`,
                        top: '50%',
                        height: 8,
                        width: 1,
                        backgroundColor: '#6b7280',
                    }}
                />
            ))}
            {ticks.map((t) => (
                <div
                    id={`timeline-ruler-tick-${t}`}
                    key={t}
                    className="absolute top-0 h-full border-l border-gray-600/60"
                    style={{ left: `${t * pixelsPerSecond}px` }}
                >
                    <span className="ml-1 absolute left-1.5 top-1 text-[8px] tabular-nums text-gray-500" style={{fontSize: 12}}>
                        {formatTime(t)}
                    </span>
                </div>
            ))}
        </div>
    );
}

interface ClipProps {
    clip: TrackClipData;
    color: string;
    pixelsPerSecond: number;
    onMove: (newStart: number) => void;
    onMoveToTrack?: (targetTrackClipsEl: HTMLElement | null, newStart: number) => void;
    onResize?: (newStart: number, newEnd: number) => void;
    onClipContextMenu?: (clip: TrackClipData, e: ReactMouseEvent) => void;
    onClipDoubleClick?: (clip: TrackClipData) => void;
    onClipSelect?: (clip: TrackClipData) => void;
    isSelected?: boolean;
    isSubtitle?: boolean;
    voiceMismatch?: boolean;
    /** Faixa de legenda oculta (is_muted): clips esmaecidos, ainda editáveis. */
    dimmed?: boolean;
}

/**
 * Waveform real do áudio: desenha em canvas os picos de amplitude
 * correspondentes à janela da mídia que o clip exibe (model Vegas:
 * começa em media_offset e dura end_time - start_time).
 */
function WaveformCanvas({
    src,
    width,
    height,
    mediaOffset,
    duration,
}: {
    src: string | null;
    width: number;
    height: number;
    mediaOffset: number;
    duration: number;
}) {
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const [peaks, setPeaks] = useState<Float32Array | null>(null);
    const [bucketsPerSecond, setBucketsPerSecond] = useState(0);

    useEffect(() => {
        if (!src) return;
        let cancelled = false;
        getAudioPeaks(src)
            .then((result) => {
                if (cancelled) return;
                setPeaks(result.peaks);
                setBucketsPerSecond(result.bucketsPerSecond);
            })
            .catch(() => {
                // sem análise: canvas fica vazio (sem waveform falsa)
            });
        return () => {
            cancelled = true;
        };
    }, [src]);

    useEffect(() => {
        const canvas = canvasRef.current;
        if (!canvas) return;
        const ctx = canvas.getContext('2d');
        if (!ctx) return;

        // Ajusta a resolução do canvas ao device pixel ratio
        const dpr = window.devicePixelRatio || 1;
        // Clips de episódio inteiro passam de 96k px de largura — acima do
        // limite de 65.535px por dimensão do Chromium, que passa a renderizar
        // o canvas como imagem quebrada. Limita o backing store e desenha a
        // waveform comprimida nele: o CSS estica de volta à largura visual.
        const maxCssW = Math.max(1000, Math.floor(32000 / Math.max(1, dpr)));
        const drawW = Math.min(width, maxCssW);
        canvas.width = Math.max(1, Math.round(drawW * dpr));
        canvas.height = Math.max(1, Math.round(height * dpr));
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, drawW, height);

        if (!peaks || bucketsPerSecond <= 0 || duration <= 0) return;

        const mid = height / 2;
        const barWidth = 2;
        const gap = 1;
        const count = Math.max(1, Math.floor(drawW / (barWidth + gap)));

        ctx.fillStyle = 'rgba(255,255,255,0.55)';

        for (let i = 0; i < count; i++) {
            // tempo na mídia que este pixel do clip representa
            const t = mediaOffset + ((i + 0.5) / count) * duration;
            const bucket = Math.floor(t * bucketsPerSecond);
            if (bucket < 0 || bucket >= peaks.length) continue;

            const amplitude = peaks[bucket];
            // silêncio real (amplitude ~0) renderiza sem barra visível
            const h = Math.max(amplitude > 0.005 ? 1 : 0, amplitude * (height - 2));
            if (h <= 0) continue;

            ctx.fillRect(
                i * (barWidth + gap),
                mid - h / 2,
                barWidth,
                h,
            );
        }
    }, [peaks, bucketsPerSecond, width, height, mediaOffset, duration]);

    return (
        <canvas
            ref={canvasRef}
            style={{ width, height, display: 'block' }}
        />
    );
}

function DraggableClip({ clip, color, pixelsPerSecond, onMove, onMoveToTrack, onResize, onClipContextMenu, onClipDoubleClick, onClipSelect, isSelected, isSubtitle, voiceMismatch, dimmed = false }: ClipProps) {
    const { t } = useTranslation('translation', {keyPrefix: 'timeline'});
    const [dragging, setDragging] = useState(false);
    const [resizingEdge, setResizingEdge] = useState<'left' | 'right' | null>(null);
    const resizeState = useRef<{ startX: number; origStart: number; origEnd: number } | null>(null);
    const dragState = useRef<{
        startX: number;
        startY: number;
        origStart: number;
        moved: boolean;
    } | null>(null);

    const width = Math.max(4, (clip.end_time - clip.start_time) * pixelsPerSecond);
    const mediaUrl = clip.media_path ? `/storage/${clip.media_path}` : null;

    const handlePointerDown = (e: ReactPointerEvent) => {
        // Apenas botão esquerdo inicia drag; botão direito é do context menu
        // (capturar o pointer do botão direito trava o clip: não há pointerup)
        if (e.button !== 0) return;
        dragState.current = {
            startX: e.clientX,
            startY: e.clientY,
            origStart: clip.start_time,
            moved: false,
        };
        setDragging(true);
        (e.target as HTMLElement).setPointerCapture(e.pointerId);
    };

    const handleResizeDown = (e: ReactPointerEvent, edge: 'left' | 'right') => {
        e.stopPropagation();
        e.preventDefault();
        setResizingEdge(edge);
        resizeState.current = {
            startX: e.clientX,
            origStart: clip.start_time,
            origEnd: clip.end_time,
        };
        const el = (e.currentTarget as HTMLElement).parentElement as HTMLElement;
        (e.target as HTMLElement).setPointerCapture(e.pointerId);
        void el;
    };

    const handleResizeMove = (e: ReactPointerEvent) => {
        if (!resizeState.current || !resizingEdge) return;
        const clipEl = (e.currentTarget as HTMLElement).parentElement as HTMLElement;
        const dx = (e.clientX - resizeState.current.startX) / pixelsPerSecond;
        const { origStart, origEnd } = resizeState.current;

        if (resizingEdge === 'left') {
            const newStart = Math.min(Math.max(0, origStart + dx), origEnd - 0.2);
            clipEl.style.left = `${newStart * pixelsPerSecond}px`;
            clipEl.style.width = `${(origEnd - newStart) * pixelsPerSecond}px`;
        } else {
            const newEnd = Math.max(origStart + 0.2, origEnd + dx);
            clipEl.style.width = `${(newEnd - origStart) * pixelsPerSecond}px`;
        }
    };

    const handleResizeUp = (e: ReactPointerEvent) => {
        if (resizeState.current && resizingEdge && onResize) {
            const dx = (e.clientX - resizeState.current.startX) / pixelsPerSecond;
            const { origStart, origEnd } = resizeState.current;
            const round = (v: number) => Math.round(v * 1000) / 1000;

            if (resizingEdge === 'left') {
                onResize(round(Math.min(Math.max(0, origStart + dx), origEnd - 0.2)), round(origEnd));
            } else {
                onResize(round(origStart), round(Math.max(origStart + 0.2, origEnd + dx)));
            }
        }
        setResizingEdge(null);
        resizeState.current = null;
    };

    const handlePointerMove = (e: ReactPointerEvent) => {
        if (!dragState.current) return;
        const dx = e.clientX - dragState.current.startX;
        const dy = e.clientY - dragState.current.startY;
        const moved = Math.abs(dx) > 2 || Math.abs(dy) > 2;
        if (moved) dragState.current.moved = true;
        else return;
        // preview em tempo real via estilo direto (sem re-render do React):
        // move em X e Y (para cruzar faixas visualmente)
        const el = e.currentTarget as HTMLElement;
        const previewStart = Math.max(0, dragState.current.origStart + dx / pixelsPerSecond);
        el.style.left = `${previewStart * pixelsPerSecond}px`;
        el.style.transform = `translateY(${dy}px)`;
        el.style.zIndex = '50';
        el.style.opacity = '0.85';
        el.style.pointerEvents = 'none';
    };

    const handlePointerUp = (e: ReactPointerEvent) => {
        if (!dragState.current) return;
        const dragged = dragState.current.moved;
        const dx = e.clientX - dragState.current.startX;
        if (!dragged) {
            // clique simples: seleciona o clip
            onClipSelect?.(clip);
        }
        if (dragged) {
            const newStart = Math.max(
                0,
                dragState.current.origStart + dx / pixelsPerSecond,
            );
            const rounded = Math.round(newStart * 1000) / 1000;
            // Detecta a faixa sob o cursor no momento do drop
            const clipEl = e.currentTarget as HTMLElement;
            clipEl.style.pointerEvents = 'none';
            const underReal = document.elementFromPoint(e.clientX, e.clientY);
            clipEl.style.pointerEvents = '';
            const clipsZone = underReal?.closest('[id$="-clips"]') as HTMLElement | null;
            const ownZone = clipEl.closest('[id$="-clips"]');
            if (
                onMoveToTrack &&
                clipsZone &&
                clipsZone !== ownZone
            ) {
                onMoveToTrack(clipsZone, rounded);
            } else {
                onMove(rounded);
            }
        }
        dragState.current = null;
        setDragging(false);
        // limpa o preview SEMPRE (micro-movimentos < 2px aplicam estilo
        // sem marcar "drag" e o clip ficava com pointerEvents:none, travado).
        // left volta ao valor real do clip: limpar com '' faria o React não
        // reaplicar o estilo inline e o clip iria para left:auto (início)
        const el = e.currentTarget as HTMLElement;
        el.style.transform = '';
        el.style.zIndex = '';
        el.style.opacity = '';
        el.style.pointerEvents = '';
        el.style.left = `${clip.start_time * pixelsPerSecond}px`;
    };

    return (
        <div
            id={`draggable-clip-${clip.id}`}
            className={`absolute top-2 flex h-10 cursor-grab items-center overflow-hidden rounded-md border px-2 text-[10px] font-medium text-white/90 shadow ${
                voiceMismatch ? 'bg-orange-500/70 border-orange-400' : color
            } ${
                dragging ? 'cursor-grabbing opacity-80' : ''
            } ${dimmed && !dragging ? 'opacity-40' : ''} ${isSelected ? 'ring-2 ring-white' : ''}`}
            style={{ left: `${clip.start_time * pixelsPerSecond}px`, width: `${width}px` }}
            onPointerDown={handlePointerDown}
            onPointerMove={handlePointerMove}
            onPointerUp={handlePointerUp}
            onDoubleClick={() => onClipDoubleClick?.(clip)}
            onContextMenu={(e) => onClipContextMenu?.(clip, e)}
            title={t('clip_drag_hint', {
                start: clip.start_time.toFixed(1),
                end: clip.end_time.toFixed(1),
            })}
        >
            {isSubtitle && clip.content && <span className="truncate">{clip.content}</span>}
            {!isSubtitle && (
                <WaveformCanvas
                    src={mediaUrl}
                    width={width}
                    height={36}
                    mediaOffset={clip.media_offset}
                    duration={clip.end_time - clip.start_time}
                />
            )}
            {onResize && (
                <>
                    <div
                        id={`draggable-clip-${clip.id}-resize-left`}
                        style={{
                            position: 'absolute',
                            left: 0,
                            top: 0,
                            height: '100%',
                            width: 8,
                            cursor: 'ew-resize',
                            zIndex: 20,
                            backgroundColor: 'rgba(255,255,255,0.0)',
                        }}
                        onMouseEnter={(e) => { (e.currentTarget as HTMLElement).style.backgroundColor = 'rgba(255,255,255,0.35)'; }}
                        onMouseLeave={(e) => { (e.currentTarget as HTMLElement).style.backgroundColor = 'rgba(255,255,255,0.0)'; }}
                        onPointerDown={(e) => handleResizeDown(e, 'left')}
                        onPointerMove={handleResizeMove}
                        onPointerUp={handleResizeUp}
                    />
                    <div
                        id={`draggable-clip-${clip.id}-resize-right`}
                        style={{
                            position: 'absolute',
                            right: 0,
                            top: 0,
                            height: '100%',
                            width: 8,
                            cursor: 'ew-resize',
                            zIndex: 20,
                            backgroundColor: 'rgba(255,255,255,0.0)',
                        }}
                        onMouseEnter={(e) => { (e.currentTarget as HTMLElement).style.backgroundColor = 'rgba(255,255,255,0.35)'; }}
                        onMouseLeave={(e) => { (e.currentTarget as HTMLElement).style.backgroundColor = 'rgba(255,255,255,0.0)'; }}
                        onPointerDown={(e) => handleResizeDown(e, 'right')}
                        onPointerMove={handleResizeMove}
                        onPointerUp={handleResizeUp}
                    />
                </>
            )}
        </div>
    );
}

interface SortableTrackRowProps {
    track: TrackData;
    pixelsPerSecond: number;
    /** Estratégia Apenas TTS: ícone de voz de referência desabilitado. */
    stsDisabled?: boolean;
    onToggleMute: (track: TrackData) => void;
    onRename: (trackId: number, name: string) => void;
    onVolumeChange: (trackId: number, volume: number) => void;
    onChooseVoice: (trackId: number) => void;
    onOpenReferenceVoice?: (trackId: number) => void;
    onMoveClip: (clipId: number, newStart: number) => void;
    onMoveClipAcrossTracks?: (clipId: number, fromTrackId: number, targetClipsEl: HTMLElement | null, newStart: number) => void;
    onResizeClip: (clipId: number, newStart: number, newEnd: number) => void;
    onContextMenu: (track: TrackData, e: ReactMouseEvent) => void;
    onClipContextMenu: (clip: TrackClipData, track: TrackData, e: ReactMouseEvent) => void;
    onClipDoubleClick: (clip: TrackClipData) => void;
    onClipSelect: (clip: TrackClipData) => void;
    selectedClipId: number | null;
    isSelected?: boolean;
    onSelect?: () => void;
    voiceName?: string;
    voiceAvatar?: string | null;
    /** Arquivo arrastado do sistema para a área de clips desta faixa. */
    onDropFile?: (track: TrackData, file: File, dropTime: number) => void;
}

function SortableTrackRow({
    track,
    pixelsPerSecond,
    stsDisabled = false,
    onToggleMute,
    onRename,
    onVolumeChange,
    onChooseVoice,
    onOpenReferenceVoice,
    onMoveClip,
    onMoveClipAcrossTracks,
    onResizeClip,
    onContextMenu,
    onClipContextMenu,
    onClipDoubleClick,
    onClipSelect,
    selectedClipId,
    isSelected,
    onSelect,
    voiceName,
    voiceAvatar,
    onDropFile,
}: SortableTrackRowProps) {
    const {
        attributes,
        listeners,
        setNodeRef,
        transform,
        transition,
        isDragging,
    } = useSortable({ id: track.id });

    const config = TYPE_CONFIG[track.type];

    // ---- Arrastar arquivo do sistema para a área de clips ----
    const clipsRef = useRef<HTMLDivElement | null>(null);
    const [fileDragOver, setFileDragOver] = useState<number | null>(null);
    // Tempo sob o cursor: a área de clips desliza com o scroll horizontal,
    // então rect.left já desconta o header e o scroll do container
    const dropTimeAt = (clientX: number) => {
        const rect = clipsRef.current?.getBoundingClientRect();
        if (!rect) return 0;
        return Math.max(0, (clientX - rect.left) / pixelsPerSecond);
    };

    return (
        <div
            id={`track-row-${track.id}`}
            ref={setNodeRef}
            // transform quebra o position:sticky do header; só aplica durante o drag
            style={
                isDragging
                    ? { transform: CSS.Transform.toString(transform), transition, position: 'relative', zIndex: 40 }
                    : undefined
            }
            onClick={() => onSelect?.()}
            className={`flex border-b border-white/5 ${isDragging ? 'z-40 opacity-80' : ''}`}
        >
            <div
                id={`track-row-${track.id}-header`}
                className="sticky left-0 z-50 shrink-0"
                style={{
                    width: `${TRACK_HEADER_WIDTH}px`,
                    backgroundColor: isSelected ? 'rgba(56, 189, 248, 0.15)' : '#111827',
                    borderLeft: isSelected ? '3px solid #38bdf8' : '3px solid transparent',
                }}
            >
                <TrackHeader
                    track={track}
                    voiceName={voiceName}
                    voiceAvatar={voiceAvatar}
                    stsDisabled={stsDisabled}
                    onRename={onRename}
                    onVolumeChange={onVolumeChange}
                    onToggleMute={onToggleMute}
                    onChooseVoice={onChooseVoice}
                    onOpenReferenceVoice={onOpenReferenceVoice}
                    dragAttributes={attributes}
                    dragListeners={listeners}
                />
            </div>

            <div
                id={`track-row-${track.id}-clips`}
                ref={clipsRef}
                className={`relative h-14 flex-1 transition-colors ${fileDragOver !== null ? 'bg-sky-400/10 ring-1 ring-inset ring-sky-400/60' : ''}`}
                style={{
                    backgroundColor: fileDragOver !== null
                        ? undefined
                        : isSelected ? 'rgba(56, 189, 248, 0.07)' : undefined,
                }}
                onContextMenu={(e) => onContextMenu(track, e)}
                onDragOver={(e) => {
                    // Só arquivos do sistema (o reordenar interno usa dnd-kit)
                    if (!e.dataTransfer.types.includes('Files')) return;
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'copy';
                    setFileDragOver(dropTimeAt(e.clientX));
                }}
                onDragLeave={(e) => {
                    if (e.currentTarget.contains(e.relatedTarget as Node)) return;
                    setFileDragOver(null);
                }}
                onDrop={(e) => {
                    if (!e.dataTransfer.types.includes('Files')) return;
                    e.preventDefault();
                    setFileDragOver(null);
                    const file = e.dataTransfer.files?.[0];
                    if (file && onDropFile) onDropFile(track, file, dropTimeAt(e.clientX));
                }}
            >
                {/* Linha-guia do ponto onde o arquivo vai cair */}
                {fileDragOver !== null && (
                    <div
                        className="pointer-events-none absolute inset-y-0 z-30 w-0.5 bg-sky-400"
                        style={{ left: `${fileDragOver * pixelsPerSecond}px` }}
                    />
                )}
                {track.clips.map((clip) => (
                    <DraggableClip
                        key={clip.id}
                        clip={clip}
                        color={config.color}
                        voiceMismatch={
                            clip.voice_id !== null &&
                            track.voice_id !== null &&
                            clip.voice_id !== track.voice_id
                        }
                        pixelsPerSecond={pixelsPerSecond}
                        onMove={(newStart) => onMoveClip(clip.id, newStart)}
                        onMoveToTrack={(clipsZone, newStart) => onMoveClipAcrossTracks?.(clip.id, track.id, clipsZone, newStart)}
                        onResize={(newStart, newEnd) => onResizeClip(clip.id, newStart, newEnd)}
                        isSubtitle={track.type === 'subtitle'}
                        dimmed={track.type === 'subtitle' && track.is_muted}
                        onClipContextMenu={(c, e) => onClipContextMenu(c, track, e)}
                        onClipDoubleClick={onClipDoubleClick}
                        onClipSelect={onClipSelect}
                        isSelected={selectedClipId === clip.id}
                    />
                ))}
            </div>
        </div>
    );
}

export default function Timeline({
    tracks,
    duration,
    contentEnd = null,
    currentTime,
    pixelsPerSecond,
    hybridStsEnabled = false,
    hasVideo = false,
    onToggleMute,
    onRename,
    onVolumeChange,
    onAddTrack,
    onReorderTracks,
    onMoveClip,
    onImportSubtitle,
    onImportAudio,
    onDropFile,
    onSplitStems,
    onSplitClipStems,
    onChooseVoice,
    onGenerateBatchVoice,
    onOpenReferenceVoice,
    onSeek,
    onMoveClipToTrack,
    onUpdateClip,
    onResizeClip,
    onGenerateClipAudio,
    onRegenerateClipAudio,
    onClipAudioHistory,
    onConvertClipVoice,
    onGenerateReferenceVoice,
    onAppendReferenceVoice,
    onDeleteTrack,
    onExportSrt,
    onExportAudio,
    onCreateClip,
    selectedTrackId,
    onSelectTrack,
    selectedClipId,
    onSelectClip,
    onDeleteClip,
    voiceNames,
    voiceAvatars,
    markers = [],
    onCreateMarker,
    onDeleteMarker,
    exportRange = null,
    onExportRangeChange,
    focusTime = null,
}: TimelineProps) {
    const { t } = useTranslation('translation', {keyPrefix: 'timeline'});
    const sensors = useSensors(
        useSensor(PointerSensor, {
            activationConstraint: { distance: 6 }, // permite clicar sem arrastar
        }),
    );

    const [activeTrackId, setActiveTrackId] = useState<number | null>(null);
    const scrollRef = useRef<HTMLDivElement | null>(null);

    // ---- Zoom do tempo (pedido do dono, 20/11/2026): expande/reduz a
    // faixa de tempo visível — mais zoom = mais precisão ao cortar ----
    const [pss, setPss] = useState(() => {
        const stored = Number(window.localStorage.getItem('fishdub.editor.pixelsPerSecond'));
        return Number.isFinite(stored) && stored >= PSS_MIN && stored <= PSS_MAX
            ? stored
            : pixelsPerSecond;
    });
    // Refs espelhando o estado para os handlers estáveis (keydown/scroll)
    const pssRef = useRef(pss);
    pssRef.current = pss;
    const currentTimeRef = useRef(currentTime);
    currentTimeRef.current = currentTime;

    // Zoom ancorado (comportamento do Sony Vegas, pedido do dono,
    // 21/11/2026): o ponto onde está o playhead (marcador vermelho) continua
    // no mesmo lugar da tela após o zoom — sem perder o foco. Com o playhead
    // fora da viewport, ancora no centro do que está visível.
    const pendingZoomScrollRef = useRef<number | null>(null);

    const computeAnchorTime = (): number => {
        const outer = scrollRef.current;
        const inner = outer?.querySelector<HTMLElement>('#timeline-tracks-scroll') ?? null;
        const totalScroll = (outer?.scrollLeft ?? 0) + (inner?.scrollLeft ?? 0);
        const viewportX = TRACK_HEADER_WIDTH + currentTimeRef.current * pssRef.current - totalScroll;
        // Playhead visível? ancora nele; senão, no centro da viewport
        if (viewportX >= 0 && viewportX <= (outer?.clientWidth ?? 0)) {
            return currentTimeRef.current;
        }
        return Math.max(0, (totalScroll + (outer?.clientWidth ?? 0) / 2 - TRACK_HEADER_WIDTH) / pssRef.current);
    };

    const applyZoom = (next: number, anchorTime: number) => {
        const clamped = Math.max(PSS_MIN, Math.min(PSS_MAX, Math.round(next)));
        if (clamped === pssRef.current) return;

        const outer = scrollRef.current;
        const inner = outer?.querySelector<HTMLElement>('#timeline-tracks-scroll') ?? null;
        const totalScroll = (outer?.scrollLeft ?? 0) + (inner?.scrollLeft ?? 0);
        // scroll total que mantém o ponto âncora na mesma posição da tela
        const viewportX = TRACK_HEADER_WIDTH + anchorTime * pssRef.current - totalScroll;
        pendingZoomScrollRef.current = Math.max(0, TRACK_HEADER_WIDTH + anchorTime * clamped - viewportX);

        setPss(clamped);
        window.localStorage.setItem('fishdub.editor.pixelsPerSecond', String(clamped));
    };

    // Aplica o scroll pendente após o re-render do novo zoom
    useEffect(() => {
        const total = pendingZoomScrollRef.current;
        if (total === null) return;
        pendingZoomScrollRef.current = null;

        const outer = scrollRef.current;
        const inner = outer?.querySelector<HTMLElement>('#timeline-tracks-scroll') ?? null;
        // O filho interno é quem efetivamente rola no layout atual (mesma
        // mecânica do wheel); o que ele não absorver vai para o externo
        if (inner) inner.scrollLeft = total;
        const rest = total - (inner?.scrollLeft ?? 0);
        if (outer) outer.scrollLeft = Math.max(0, rest);
    }, [pss]);

    // "Ir para o marcador" (lista no transporte): centraliza a viewport no
    // tempo pedido — o clique no dropdown chama o seek e este efeito rola
    useEffect(() => {
        if (!focusTime) return;
        const outer = scrollRef.current;
        if (!outer) return;
        const inner = outer.querySelector<HTMLElement>('#timeline-tracks-scroll');
        const target = Math.max(0, TRACK_HEADER_WIDTH + focusTime.time * pss - outer.clientWidth / 2);
        if (inner) inner.scrollLeft = target;
        outer.scrollLeft = Math.max(0, target - (inner?.scrollLeft ?? 0));
    }, [focusTime?.nonce, pss, focusTime]);

    // Atalhos de zoom (pedido do dono, 21/11/2026): + aumenta, - diminui —
    // mesmos passos dos botões. Ignora digitação em campos de texto
    const zoomButtonsRef = useRef<{ in: () => void; out: () => void }>({ in: () => {}, out: () => {} });
    zoomButtonsRef.current.in = () => applyZoom(pss * 1.5, computeAnchorTime());
    zoomButtonsRef.current.out = () => applyZoom(pss / 1.5, computeAnchorTime());

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement | null;
            if (target && ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)) return;

            if (e.key === '+' || e.key === '=' || e.key === 'Add') {
                zoomButtonsRef.current.in();
            } else if (e.key === '-' || e.key === 'Subtract') {
                zoomButtonsRef.current.out();
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, []);

    // ---- Seleção do trecho exportado (inicial/final) arrastando a régua ----
    const [rangeDraft, setRangeDraft] = useState<ExportRange | null>(null);
    const rangeDragRef = useRef<{
        mode: 'new' | 'start' | 'end';
        anchorTime: number;
        moved: boolean;
    } | null>(null);

    // ---- Modal de nome do marcador ----
    const [markerModal, setMarkerModal] = useState<{ time: number; draft: string } | null>(null);
    const [rulerContextMenu, setRulerContextMenu] = useState<{ x: number; y: number; time: number } | null>(null);
    const [markerContextMenu, setMarkerContextMenu] = useState<{ x: number; y: number; marker: TimelineMarkerData } | null>(null);
    const [contextMenu, setContextMenu] = useState<{
        x: number;
        y: number;
        track: TrackData;
        clickedTime: number;
    } | null>(null);
    const [clipContextMenu, setClipContextMenu] = useState<{
        x: number;
        y: number;
        clip: TrackClipData;
        track: TrackData;
    } | null>(null);
    const [editingClip, setEditingClip] = useState<{
        clip: TrackClipData | null; // null = novo clip
        track: TrackData;
        draft: string;
    } | null>(null);
    const [confirmDelete, setConfirmDelete] = useState<TrackData | null>(null);
    const activeTrack = tracks.find((t) => t.id === activeTrackId) ?? null;
    const visibleTracks = tracks.filter((t) => t.type !== 'video');

    // ---- Preserva o scroll da timeline quando os dados do servidor
    // substituem o estado local (excluir clip, undo...): a resposta do
    // Inertia re-renderiza a lista e o scroll horizontal voltava ao zero
    // (bug do 21/11/2026). Captura contínua via evento scroll e restaura
    // antes do paint na próxima mudança de tracks.
    const scrollPosRef = useRef({ left: 0, top: 0 });
    useEffect(() => {
        const el = scrollRef.current;
        if (!el) return;
        const capture = () => {
            const inner = el.querySelector<HTMLElement>('#timeline-tracks-scroll');
            scrollPosRef.current = {
                left: el.scrollLeft + (inner?.scrollLeft ?? 0),
                top: inner?.scrollTop ?? 0,
            };
        };
        capture();
        el.addEventListener('scroll', capture, { capture: true, passive: true });

        return () => el.removeEventListener('scroll', capture, { capture: true } as EventListenerOptions);
    }, []);
    useLayoutEffect(() => {
        const outer = scrollRef.current;
        if (!outer) return;
        const inner = outer.querySelector<HTMLElement>('#timeline-tracks-scroll');
        const { left, top } = scrollPosRef.current;
        if (inner) inner.scrollLeft = left;
        // o que o interno não absorver (limite de scroll) vai para o externo
        outer.scrollLeft = Math.max(0, left - (inner?.scrollLeft ?? 0));
        if (inner && top > 0) inner.scrollTop = top;
    }, [tracks]);

    const timelineWidth = Math.max(duration * pss, 600);

    // Scroll do mouse rola a timeline na horizontal (pedido do dono,
    // 07/11/2026): pra baixo avança, pra cima retrocede. Listener nativo
    // non-passive porque o onWheel do React é passive e o preventDefault
    // nele não funciona — o scroll vertical do elemento interno vencia.
    useEffect(() => {
        const el = scrollRef.current;
        if (!el) return;
        const onWheel = (e: WheelEvent) => {
            if (e.deltaY === 0) return; // deltaX puro (trackpad/shift): nativo
            e.preventDefault();
            // Firefox reporta deltaMode em linhas/páginas, não pixels
            const dy = e.deltaMode === 1
                ? e.deltaY * 40
                : e.deltaMode === 2
                    ? e.deltaY * el.clientWidth
                    : e.deltaY;
            // O conteúdo largo vive no filho interno (overflow-y-auto): por
            // spec seu overflow-x vira auto e é ELE quem efetivamente rola —
            // o container externo nem transborda (scrollLeft fica em 0).
            // Aplicar nos dois cobre os dois casos: o que não transborda
            // simplesmente ignora a mudança.
            el.scrollLeft += dy;
            const inner = el.querySelector<HTMLElement>('#timeline-tracks-scroll');
            if (inner) inner.scrollLeft += dy;
        };
        el.addEventListener('wheel', onWheel, { passive: false });
        return () => el.removeEventListener('wheel', onWheel);
    }, []);

    // Tempo sob o cursor na régua (mesmo referencial do seek)
    const timeFromRulerX = (clientX: number): number => {
        const rulerEl = document.getElementById('timeline-ruler-container');
        if (!rulerEl) return 0;
        const x = clientX - rulerEl.getBoundingClientRect().left;

        return Math.max(0, Math.min(duration, x / pss));
    };

    // ---- Seleção do trecho exportado (pedido do dono, 20/11/2026):
    // mousedown na régua inicia; arrastar desenha o trecho; soltar confirma
    // (clique simples continua só seek). Handles do trecho já salvo
    // ajustam a borda correspondente.
    const beginRangeDrag = (mode: 'new' | 'start' | 'end', anchorTime: number) => {
        const base = exportRange ?? { start: anchorTime, end: anchorTime };
        rangeDragRef.current = { mode, anchorTime, moved: false };
        setRangeDraft(mode === 'new' ? { start: anchorTime, end: anchorTime } : { ...base });

        const onMove = (e: MouseEvent) => {
            const drag = rangeDragRef.current;
            if (!drag) return;
            drag.moved = true;
            const time = timeFromRulerX(e.clientX);
            if (drag.mode === 'start') {
                setRangeDraft({ start: Math.min(time, base.end), end: base.end });
            } else if (drag.mode === 'end') {
                setRangeDraft({ start: base.start, end: Math.max(time, base.start) });
            } else {
                setRangeDraft({ start: Math.min(drag.anchorTime, time), end: Math.max(drag.anchorTime, time) });
            }
        };
        const onUp = () => {
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
            const drag = rangeDragRef.current;
            rangeDragRef.current = null;
            setRangeDraft((draft) => {
                // Clique simples (sem arrastar) na régua = só seek; trecho
                // pequeno demais não seleciona (reclique sem drag limpa)
                if (!drag || !drag.moved || !draft || draft.end - draft.start < 0.05) {
                    if (drag?.mode === 'new') onExportRangeChange?.(null);
                    return null;
                }
                onExportRangeChange?.({
                    start: Math.round(draft.start * 1000) / 1000,
                    end: Math.round(draft.end * 1000) / 1000,
                });
                return null;
            });
        };
        document.addEventListener('mousemove', onMove);
        document.addEventListener('mouseup', onUp);
    };

    const handleDragStart = (event: DragStartEvent) => {
        setActiveTrackId(event.active.id as number);
    };

    const handleDragEnd = (event: DragEndEvent) => {
        setActiveTrackId(null);
        const { active, over } = event;
        if (!over || active.id === over.id) return;

        const oldIndex = visibleTracks.findIndex((t) => t.id === active.id);
        const newIndex = visibleTracks.findIndex((t) => t.id === over.id);
        if (oldIndex === -1 || newIndex === -1) return;

        const reordered = arrayMove(visibleTracks, oldIndex, newIndex);
        onReorderTracks(reordered.map((t) => t.id));
    };

    const handleContextMenu = (track: TrackData, e: ReactMouseEvent) => {
        e.preventDefault();
        // Clique sobre um clip: o menu do clip (gerar áudio etc.) tem
        // prioridade — só abre o menu da faixa em área vazia
        if ((e.target as HTMLElement).closest('[id^="draggable-clip-"]')) {
            return;
        }
        // tempo clicado na timeline (mesmo cálculo do seek)
        const scrollEl = document.getElementById('timeline-scroll');
        const scrollLeft = scrollEl?.scrollLeft ?? 0;
        const clickedTime = Math.max(0, e.clientX - (scrollEl?.getBoundingClientRect().left ?? 0) + scrollLeft - TRACK_HEADER_WIDTH) / pss;
        setContextMenu({ x: e.clientX, y: e.clientY, track, clickedTime: Math.min(clickedTime, duration) });
    };

    const closeContextMenu = () => setContextMenu(null);

    // Menu de contexto da RÉGUA: criar marcador no tempo clicado
    const handleRulerContextMenu = (e: ReactMouseEvent) => {
        e.preventDefault();
        setRulerContextMenu({ x: e.clientX, y: e.clientY, time: timeFromRulerX(e.clientX) });
    };

    const closeClipContextMenu = () => setClipContextMenu(null);

    const handleClipContextMenu = (clip: TrackClipData, track: TrackData, e: ReactMouseEvent) => {
        e.preventDefault();
        e.stopPropagation();
        // Botão direito também SELECIONA o clip (pedido do dono, 24/11/2026):
        // o "Gerar em lote" do menu começa nele e segue até o fim da faixa
        onSelectClip(clip.id, track.id);
        setClipContextMenu({ x: e.clientX, y: e.clientY, clip, track });
    };

    const contextMenuItems = (): ContextMenuItem[] => {
        if (!contextMenu) return [];
        const { track } = contextMenu;
        const isEmpty = track.clips.length === 0;

        const items: ContextMenuItem[] = [];

        // Marcador da timeline (pedido do dono, 20/11/2026): botão direito
        // em qualquer ponto → cria no tempo clicado
        items.push({
            label: t('marker_menu_create'),
            icon: <Plus size={15} />,
            onSelect: () => setMarkerModal({ time: contextMenu.clickedTime, draft: '' }),
        });

        if (track.type === 'subtitle') {
            items.push({
                label: t('menu_add_text'),
                icon: <Plus size={15} />,
                onSelect: () => setEditingClip({ clip: null, track, draft: '' }),
            });
            items.push({
                label: isEmpty ? t('menu_import_subtitle') : t('menu_import_subtitle_replace'),
                icon: <Upload size={15} />,
                onSelect: () => onImportSubtitle(track.id),
            });
            items.push({
                label: t('menu_save_subtitle'),
                icon: <Download size={15} />,
                onSelect: () => onExportSrt(track.id),
            });
        }

        if (track.type === 'audio') {
            items.push({
                label: t('menu_import_audio'),
                icon: <Upload size={15} />,
                onSelect: () => onImportAudio(track.id),
            });
            items.push({
                label: t('menu_save_audio'),
                icon: <Download size={15} />,
                onSelect: () => onExportAudio(track.id),
            });
        }

        if (track.type === 'audio') {
            items.push({
                label: t('menu_choose_voice'),
                icon: <Mic size={15} />,
                onSelect: () => onChooseVoice(track.id),
            });

            // Regerar em lote: refaz todos os áudios já gerados da faixa com
            // o locutor atribuído (e a voz de referência do STS, quando
            // houver) usando um motor escolhido no modal
            items.push({
                label: t('menu_batch_voice'),
                icon: <ListMusic size={15} />,
                onSelect: () => onGenerateBatchVoice?.(track.id),
            });

            if (isEmpty) {
                items.push({
                    label: t('menu_split_stems'),
                    icon: <Split size={15} />,
                    onSelect: onSplitStems,
                });
            }
        }

        // sempre o último item (convenção de menus destrutivos no final)
        items.push({
            label: t('menu_delete_track'),
            icon: <Trash2 size={15} />,
            danger: true,
            onSelect: () => setConfirmDelete(track),
        });

        return items;
    };

    const audioClipMenuItems = (): ContextMenuItem[] => {
        if (!clipContextMenu) return [];
        const { track, clip } = clipContextMenu;
        const isGenerated = Boolean(clip.content && clip.media_path);
        const items: ContextMenuItem[] = [];

        if (isGenerated) {
            items.push({
                label: t('menu_regenerate_audio'),
                icon: <Mic size={15} />,
                onSelect: () => {
                    onRegenerateClipAudio(track.id, clip.id);
                    closeClipContextMenu();
                },
            });

            // Só habilitado com o modelo híbrido (TTS+STS) ativo E voz de
            // referência vinculada à faixa deste clip
            const stsReady = Boolean(hybridStsEnabled && track.reference_voice);
            items.push({
                label: t('menu_convert_sts'),
                icon: <AudioLines size={15} />,
                disabled: !stsReady,
                title: stsReady
                    ? undefined
                    : hybridStsEnabled
                        ? t('sts_need_reference')
                        : t('sts_enable_hybrid'),
                onSelect: () => {
                    onConvertClipVoice(track.id, clip.id);
                    closeClipContextMenu();
                },
            });
        }

        // Gerar em lote a partir deste clip (pedido do dono, 24/11/2026): o
        // botão direito já selecionou o clip — o modal começa nele e segue
        // até o fim da faixa (mesmo fluxo do menu da faixa)
        if (onGenerateBatchVoice) {
            items.push({
                label: t('menu_batch_voice'),
                icon: <ListMusic size={15} />,
                onSelect: () => {
                    onGenerateBatchVoice(track.id);
                    closeClipContextMenu();
                },
            });
        }

        // "Gerar voz de referência" — qualquer clip com áudio na janela
        // compatível do cadastro (3–60s, regra do backend) e vídeo no capítulo
        // (o avatar vem do frame do vídeo)
        if (clip.media_path && onGenerateReferenceVoice) {
            const clipDuration = clip.end_time - clip.start_time;
            const sizeOk = clipDuration >= 3 && clipDuration <= 60;
            items.push({
                label: t('menu_reference_voice'),
                icon: <UserRoundPlus size={15} />,
                disabled: !sizeOk || !hasVideo,
                title: !hasVideo
                    ? t('menu_reference_voice_need_video')
                    : !sizeOk
                        ? t('menu_reference_voice_bad_size')
                        : undefined,
                onSelect: () => {
                    onGenerateReferenceVoice(track.id, clip.id);
                    closeClipContextMenu();
                },
            });

            // "+ voz de referência (Existente)": acrescenta o áudio deste
            // clip ao clipe de uma voz de referência escolhida no modal
            // (até completar 60 s — o excesso é cortado no backend)
            if (onAppendReferenceVoice) {
                items.push({
                    label: t('menu_append_reference'),
                    icon: <ListPlus size={15} />,
                    onSelect: () => {
                        onAppendReferenceVoice(track.id, clip.id);
                        closeClipContextMenu();
                    },
                });
            }
        }

        items.push(
            {
                label: t('menu_split_vocal'),
                icon: <MicVocal size={15} />,
                disabled: isGenerated,
                onSelect: () => {
                    onSplitClipStems(track.id, clip.id, 'vocal');
                    closeClipContextMenu();
                },
            },
            {
                label: t('menu_split_instrumental'),
                icon: <Piano size={15} />,
                disabled: isGenerated,
                onSelect: () => {
                    onSplitClipStems(track.id, clip.id, 'instrumental');
                    closeClipContextMenu();
                },
            },
            {
                label: t('menu_split_both'),
                icon: <Layers size={15} />,
                disabled: isGenerated,
                onSelect: () => {
                    onSplitClipStems(track.id, clip.id, 'both');
                    closeClipContextMenu();
                },
            },
            {
                label: t('menu_remove_audio'),
                icon: <Trash2 size={15} />,
                danger: true,
                onSelect: () => {
                    onDeleteClip(track.id, clip.id);
                    closeClipContextMenu();
                },
            },
        );

        return items;
    };

    return (
        <div
            id="timeline"
            className="flex min-h-0 flex-1 flex-col overflow-hidden border-t border-white/10 bg-gray-950"
            // Contexto de empilhamento próprio: os z-indexes internos (régua,
            // playhead, marcadores) não competem com os modais globais (z-50)
            // — a tag do marcador ficava POR CIMA dos modais (bug do 22/11)
            style={{ isolation: 'isolate' }}
        >
            {/* Toolbar */}
            <div id="timeline-toolbar" className="flex h-10 shrink-0 items-center gap-2 border-b border-white/10 bg-gray-900 px-3">
                <span className="text-xs font-medium uppercase tracking-wide text-gray-500">
                    {t('toolbar_title')}
                </span>
                <span className="text-xs font-medium tabular-nums text-gray-400">
                    {formatTimeWithMs(currentTime)}
                </span>
                <span className="hidden text-[10px] text-gray-600 lg:block">
                    {t('toolbar_hint')}
                </span>
                <div id="timeline-toolbar-actions" className="ml-auto flex items-center gap-1">
                    {/* Zoom do tempo (pedido do dono, 20/11/2026): expande/reduz
                    a faixa de tempo visível — mais zoom, mais precisão ao cortar */}
                    <div className="mr-2 flex items-center gap-1.5 border-r border-white/10 pr-3">
                        <button
                            type="button"
                            onClick={zoomButtonsRef.current.out}
                            className="flex h-6 w-6 items-center justify-center rounded-md text-gray-400 transition hover:bg-white/10 hover:text-white"
                            title={`${t('zoom_out_title')} (−)`}
                        >
                            <Minus size={13} />
                        </button>
                        <input
                            id="timeline-zoom"
                            type="range"
                            min={PSS_MIN}
                            max={PSS_MAX}
                            step={1}
                            value={pss}
                            onChange={(e) => applyZoom(Number(e.target.value), computeAnchorTime())}
                            className="w-24 accent-sky-500"
                            title={t('zoom_label')}
                        />
                        <button
                            type="button"
                            onClick={zoomButtonsRef.current.in}
                            className="flex h-6 w-6 items-center justify-center rounded-md text-gray-400 transition hover:bg-white/10 hover:text-white"
                            title={`${t('zoom_in_title')} (+)`}
                        >
                            <Plus size={13} />
                        </button>
                    </div>

                    {exportRange && (
                        <span
                            id="timeline-export-range-chip"
                            className="mr-2 flex items-center gap-2 rounded-md border border-blue-500/40 bg-blue-500/10 px-2 py-1 text-[11px] font-medium text-blue-300"
                        >
                            {t('range_chip', { start: formatTimeWithMs(exportRange.start), end: formatTimeWithMs(exportRange.end) })}
                            <button
                                type="button"
                                onClick={() => onExportRangeChange?.(null)}
                                className="text-blue-300 transition hover:text-white"
                                title={t('range_clear_title')}
                            >
                                <X size={12} />
                            </button>
                        </span>
                    )}

                    <button
                        onClick={() => onAddTrack('audio')}
                        className="flex items-center gap-1 rounded-md px-2 py-1 text-xs text-emerald-400 transition hover:bg-emerald-500/10"
                        title={t('add_audio_track_title')}
                    >
                        <Plus size={14} />
                        {t('audio_track')}
                    </button>
                    <button
                        onClick={() => onAddTrack('subtitle')}
                        className="flex items-center gap-1 rounded-md px-2 py-1 text-xs text-amber-400 transition hover:bg-amber-500/10"
                        title={t('add_subtitle_track_title')}
                    >
                        <Plus size={14} />
                        {t('subtitle_track')}
                    </button>
                </div>
            </div>

            <DndContext
                sensors={sensors}
                collisionDetection={closestCenter}
                onDragStart={handleDragStart}
                onDragEnd={handleDragEnd}
            >
                {/* Área rolável */}
                    <div
                        id="timeline-scroll"
                        ref={scrollRef}
                        className="relative min-h-0 flex-1 overflow-x-auto overflow-y-hidden"
                        onClick={(e) => {
                            if (e.button !== 0) return;
                            // seek apenas ao clicar na régua
                            const target = e.target as HTMLElement;
                            const inRuler = target.closest('#timeline-ruler-header');
                            if (!inRuler) return;
                            onSelectTrack(null);
                            // Posição relativa ao container da régua: seu rect já
                            // reflete header + scroll horizontal de qualquer ancestral
                            const rulerEl = document.getElementById('timeline-ruler-container');
                            if (!rulerEl) return;
                            const rulerRect = rulerEl.getBoundingClientRect();
                            const x = e.clientX - rulerRect.left;
                            const time = Math.max(0, Math.min(duration, x / pss));
                            onSeek(Math.round(time * 1000) / 1000);
                        }}
                    >
                        <div
                            id="timeline-tracks-scroll"
                            className="overflow-y-auto"
                            style={{ height: '100%' }}
                        >
                        <div
                            id="timeline-content"
                            className="relative min-h-full flex flex-col"
                            style={{
                                width: TRACK_HEADER_WIDTH + timelineWidth - 50,
                            }}
                        >
                            {/* Régua */}
                            <div id="timeline-ruler-header" className="sticky top-0 z-50 flex border-b border-white/10 bg-gray-900">
                                <div
                                    id="timeline-ruler-header-spacer"
                                    className="sticky left-0 z-50 shrink-0 border-r border-white/10 bg-gray-900"
                                    style={{ width: `${TRACK_HEADER_WIDTH}px` }}
                                />
                                <div
                                    id="timeline-ruler-container"
                                    className="relative cursor-text"
                                    style={{ width: `${timelineWidth}px` }}
                                    onMouseDown={(e) => {
                                        if (e.button !== 0) return;
                                        // arraste na régua seleciona o trecho exportado; clique simples segue só seek
                                        beginRangeDrag('new', timeFromRulerX(e.clientX));
                                    }}
                                    onContextMenu={handleRulerContextMenu}
                                >
                                <TimeRuler duration={duration} pixelsPerSecond={pss} />
                                {/* Fim do conteúdo (pedido do dono, 24/11/2026): a
                                régua sempre tem folga após o último clip/vídeo —
                                a linha tracejada marca onde o projeto acaba e é
                                ali que se arrasta/inclui mídia para estender */}
                                {contentEnd !== null && contentEnd > 0 && contentEnd < duration - 0.5 && (
                                    <div
                                        id="timeline-content-end"
                                        className="pointer-events-none absolute"
                                        style={{left: `${contentEnd * pss}px`, top: 0, bottom: 0, zIndex: 30}}
                                    >
                                        <div className="absolute inset-y-0 w-0 border-l border-dashed border-white/25" />
                                        <span className="absolute left-1.5 top-9 max-w-48 truncate rounded bg-gray-800/90 px-1.5 py-0.5 text-[10px] text-gray-500">
                                            {t('content_end_label')}
                                        </span>
                                    </div>
                                )}
                                {/* Marcador do playhead na régua */}
                                <div
                                    id="timeline-ruler-playhead"
                                    className="pointer-events-none absolute"
                                    style={{
                                        left: `${currentTime * pss}px`,
                                        top: 0,
                                        bottom: 0,
                                        width: 2,
                                        backgroundColor: '#ef4444',
                                        zIndex: 40,
                                    }}
                                >
                                    <span
                                        id="timeline-ruler-playhead-cursor"
                                        className="absolute -left-[5px] top-0 h-0 w-0 border-x-[6px] border-t-[8px] border-x-transparent border-t-red-500"
                                    />
                                </div>
                                </div>
                            </div>

                            {/* Faixas ordenáveis */}
                            <SortableContext
                                items={visibleTracks.map((t) => t.id)}
                                strategy={verticalListSortingStrategy}
                            >
                            {visibleTracks.map((track) => (
                                <SortableTrackRow
                                    key={track.id}
                                    track={track}
                                    pixelsPerSecond={pss}
                                    onDropFile={onDropFile}
                                    stsDisabled={!hybridStsEnabled}
                                    onMoveClip={(clipId, newStart) =>
                                        onMoveClip(track.id, clipId, newStart)
                                    }
                                    onMoveClipAcrossTracks={(clipId, fromTrackId, targetClipsEl, newStart) => {
                                        const targetId = Number(targetClipsEl?.id?.replace('track-row-', '').replace('-clips', ''));
                                        if (targetId && targetId !== fromTrackId) {
                                            onMoveClipToTrack(clipId, fromTrackId, targetId, newStart);
                                        }
                                    }}
                                    onResizeClip={(clipId, newStart, newEnd) =>
                                        onResizeClip(track.id, clipId, newStart, newEnd)
                                    }
                                    onClipContextMenu={handleClipContextMenu}
                                    onClipDoubleClick={(clip) => {
                                        if (track.type === 'subtitle') {
                                            setEditingClip({ clip, track, draft: clip.content ?? '' });
                                        } else if (track.type === 'audio') {
                                            onClipAudioHistory(track.id, clip.id);
                                        }
                                    }}
                                    isSelected={selectedTrackId === track.id}
                                    onSelect={() => onSelectTrack(track.id)}
                                    onClipSelect={(c) => onSelectClip(c.id, track.id)}
                                    selectedClipId={selectedClipId}
                                    onToggleMute={onToggleMute}
                                    onRename={onRename}
                                    onVolumeChange={onVolumeChange}
                                    onChooseVoice={onChooseVoice}
                                    onOpenReferenceVoice={onOpenReferenceVoice}
                                    voiceName={voiceNames[track.id]}
                                    voiceAvatar={voiceAvatars[track.id] ?? null}
                                    onContextMenu={handleContextMenu}
                                />
                            ))}
                            </SortableContext>

                            {/* Trecho selecionado para exportação (inicial/final):
                            moldura azul ponta a ponta; durante o arraste mostra
                            o preview; bordas com handle de ajuste quando salvo */}
                            {(() => {
                                const range = rangeDraft ?? exportRange;
                                if (!range) return null;
                                return (
                                    <div
                                        id="timeline-export-range"
                                        className="pointer-events-none absolute top-0 bottom-0"
                                        style={{
                                            left: `${TRACK_HEADER_WIDTH + range.start * pss}px`,
                                            width: `${Math.max(2, (range.end - range.start) * pss)}px`,
                                            backgroundColor: 'rgba(59,130,246,0.12)',
                                            borderLeft: '2px solid rgb(59,130,246)',
                                            borderRight: '2px solid rgb(59,130,246)',
                                            zIndex: 35,
                                        }}
                                    />
                                );
                            })()}
                            {exportRange && !rangeDraft && (
                                <>
                                    <div
                                        id="timeline-export-range-handle-start"
                                        className="absolute top-0 bottom-0 w-2 cursor-col-resize"
                                        style={{ left: `${TRACK_HEADER_WIDTH + exportRange.start * pss - 5}px`, zIndex: 36 }}
                                        onMouseDown={(e) => {
                                            if (e.button !== 0) return;
                                            e.stopPropagation();
                                            beginRangeDrag('start', timeFromRulerX(e.clientX));
                                        }}
                                    />
                                    <div
                                        id="timeline-export-range-handle-end"
                                        className="absolute top-0 bottom-0 w-2 cursor-col-resize"
                                        style={{ left: `${TRACK_HEADER_WIDTH + exportRange.end * pss - 5}px`, zIndex: 36 }}
                                        onMouseDown={(e) => {
                                            if (e.button !== 0) return;
                                            e.stopPropagation();
                                            beginRangeDrag('end', timeFromRulerX(e.clientX));
                                        }}
                                    />
                                </>
                            )}

                            {/* Marcadores (pedido do dono, 20/11/2026): linha azul
                            ponta a ponta (a vermelha é o playhead), flag no topo e
                            TAG com o nome SEMPRE visível (acima da régua) + tooltip
                            nativo com o tempo; botão direito remove. O wrapper tem
                            12px de largura para o hover/menu acertarem (a linha é
                            só de 2px — hover nela era impossível, bug do 22/11) */}
                            {markers.map((marker) => (
                                <div
                                    key={marker.id}
                                    id={`timeline-marker-${marker.id}`}
                                    className="pointer-events-auto absolute top-0 bottom-0"
                                    style={{
                                        left: `${TRACK_HEADER_WIDTH + marker.time * pss - 6}px`,
                                        width: '12px',
                                        zIndex: 55,
                                    }}
                                    title={`${marker.name} — ${formatTimeWithMs(marker.time)}`}
                                    onContextMenu={(e) => {
                                        e.preventDefault();
                                        setMarkerContextMenu({ x: e.clientX, y: e.clientY, marker });
                                    }}
                                >
                                    {/* linha azul ponta a ponta */}
                                    <div className="absolute inset-y-0 left-1/2 w-0.5 -translate-x-1/2 bg-blue-500" />
                                    {/* flag no topo */}
                                    <div className="absolute left-1/2 top-0 h-0 w-0 -translate-x-1/2 border-x-[6px] border-t-[8px] border-x-transparent border-t-blue-500 shadow-[0_0_4px_rgba(59,130,246,0.8)]" />
                                    {/* tag com o nome — sempre visível */}
                                    <div className="absolute left-1/2 top-2 w-max max-w-36 -translate-x-1/2 truncate rounded bg-blue-600 px-1.5 py-0.5 text-[10px] font-semibold whitespace-nowrap text-white shadow">
                                        {marker.name}
                                    </div>
                                </div>
                            ))}

                            {/* Playhead */}
                            <div
                            id="timeline-playhead"
                            className="pointer-events-none absolute top-0 bottom-0"
                            style={{
                                left: `${TRACK_HEADER_WIDTH + currentTime * pss}px`,
                                width: '2px',
                                backgroundColor: 'rgb(239 68 68)',
                                zIndex: 40,
                            }}
                        >
            <div id="timeline-playhead-marker" className="absolute -left-[5px] top-0 h-0 w-0 border-x-[6px] border-t-[8px] border-x-transparent border-t-red-500 shadow-[0_0_4px_rgba(239,68,68,0.8)]" />
                            </div>
                        </div>
                        </div>
                    </div>

                <DragOverlay dropAnimation={null}>
                    {activeTrack && (
                        <div id="timeline-drag-overlay" className="flex w-44 items-center gap-2 rounded-md border border-white/20 bg-gray-800 px-3 py-2 opacity-90 shadow-xl">
                            {(() => {
                                const Icon = TYPE_CONFIG[activeTrack.type].icon;
                                return <Icon size={14} className="text-gray-400" />;
                            })()}
                            <span className="truncate text-xs font-medium text-gray-200">
                                {activeTrack.name}
                            </span>
                        </div>
                    )}
                </DragOverlay>
            </DndContext>

            {contextMenu && contextMenuItems().length > 0 && (
                <ContextMenu
                    x={contextMenu.x}
                    y={contextMenu.y}
                    items={contextMenuItems()}
                    onClose={closeContextMenu}
                />
            )}

            {clipContextMenu && clipContextMenu.track.type === 'subtitle' && (
                <ContextMenu
                    x={clipContextMenu.x}
                    y={clipContextMenu.y}
                    items={[
                        {
                            label: t('menu_generate_audio'),
                            icon: <Mic size={15} />,
                            onSelect: () => {
                                onGenerateClipAudio(clipContextMenu.track.id, clipContextMenu.clip.id);
                                closeClipContextMenu();
                            },
                        },
                        {
                            label: t('menu_regenerate_audio'),
                            icon: <Split size={15} />,
                            onSelect: () => {
                                onGenerateClipAudio(clipContextMenu.track.id, clipContextMenu.clip.id);
                                closeClipContextMenu();
                            },
                        },
                    ]}
                    onClose={closeClipContextMenu}
                />
            )}

            {clipContextMenu && clipContextMenu.track.type === 'audio' && (
                <ContextMenu
                    x={clipContextMenu.x}
                    y={clipContextMenu.y}
                    items={audioClipMenuItems()}
                    onClose={closeClipContextMenu}
                />
            )}

            {rulerContextMenu && (
                <ContextMenu
                    x={rulerContextMenu.x}
                    y={rulerContextMenu.y}
                    items={[
                        {
                            label: t('marker_menu_create'),
                            icon: <Plus size={15} />,
                            onSelect: () => {
                                setMarkerModal({ time: rulerContextMenu.time, draft: '' });
                                setRulerContextMenu(null);
                            },
                        },
                    ]}
                    onClose={() => setRulerContextMenu(null)}
                />
            )}

            {markerContextMenu && (
                <ContextMenu
                    x={markerContextMenu.x}
                    y={markerContextMenu.y}
                    items={[
                        {
                            label: t('marker_menu_delete'),
                            icon: <Trash2 size={15} />,
                            onSelect: () => {
                                onDeleteMarker?.(markerContextMenu.marker.id);
                                setMarkerContextMenu(null);
                            },
                        },
                    ]}
                    onClose={() => setMarkerContextMenu(null)}
                />
            )}

            {markerModal && (
                <div
                    id="marker-modal-backdrop"
                    className="fixed inset-0 z-[9998] flex items-center justify-center bg-black/70"
                    onClick={() => setMarkerModal(null)}
                >
                    <div
                        id="marker-modal"
                        className="w-96 rounded-xl border border-white/10 bg-gray-800 p-6 shadow-2xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h3 className="text-lg font-bold text-white">
                            {t('marker_modal_title')}
                        </h3>
                        <p className="mt-1 text-xs tabular-nums text-gray-400">
                            {formatTimeWithMs(markerModal.time)}
                        </p>
                        <input
                            id="marker-name-input"
                            type="text"
                            value={markerModal.draft}
                            onChange={(e) => setMarkerModal({ ...markerModal, draft: e.target.value })}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && markerModal.draft.trim()) {
                                    onCreateMarker?.(markerModal.time, markerModal.draft.trim());
                                    setMarkerModal(null);
                                }
                            }}
                            placeholder={t('marker_name_placeholder')}
                            autoFocus
                            className="mt-4 block w-full rounded-md border border-gray-600 bg-gray-900 px-3 py-2 text-sm text-white placeholder-gray-500 focus:border-sky-500 focus:outline-none"
                        />
                        <div className="mt-4 flex justify-end gap-3">
                            <button
                                type="button"
                                onClick={() => setMarkerModal(null)}
                                className="rounded-lg border border-white/10 px-4 py-2 text-sm font-medium text-gray-300 transition hover:bg-white/5"
                            >
                                {t('cancel')}
                            </button>
                            <button
                                type="button"
                                disabled={!markerModal.draft.trim()}
                                onClick={() => {
                                    onCreateMarker?.(markerModal.time, markerModal.draft.trim());
                                    setMarkerModal(null);
                                }}
                                className="rounded-lg bg-sky-500 px-4 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-40"
                            >
                                {t('save')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {editingClip && (
                <div
                    id="clip-text-editor-backdrop"
                    className="fixed inset-0 z-[9998] flex items-center justify-center bg-black/70"
                    onClick={() => setEditingClip(null)}
                >
                    <div
                        id="clip-text-editor"
                        style={{ width: '70vw' }}
                        className="rounded-lg border border-white/10 bg-gray-800 p-5 shadow-2xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h3 className="text-sm font-semibold text-white">
                            {t('edit_subtitle')}
                        </h3>
                        <textarea
                            id="clip-text-editor-input"
                            value={editingClip.draft}
                            onChange={(e) =>
                                setEditingClip({ ...editingClip, draft: e.target.value })
                            }
                            rows={10}
                            autoFocus
                            className="mt-3 block w-full rounded-md border border-gray-600 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-500 focus:outline-none"
                        />
                        <div className="mt-4 flex justify-end gap-3">
                            <button
                                type="button"
                                onClick={() => setEditingClip(null)}
                                className="rounded-md p-4 py-2 text-sm text-gray-400 hover:text-white"
                            >
                                {t('cancel')}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    if (editingClip.clip) {
                                        onUpdateClip(editingClip.track.id, editingClip.clip.id, {
                                            content: editingClip.draft,
                                        });
                                    } else {
                                        // novo clip: usa o tempo clicado no context menu
                                        const start = contextMenu?.clickedTime ?? currentTime;
                                        onCreateClip(editingClip.track.id, editingClip.draft, Math.round(start * 1000) / 1000);
                                    }
                                    setEditingClip(null);
                                }}
                                className="rounded-md bg-sky-500 p-4 py-2 text-sm font-semibold text-gray-950 hover:bg-sky-400"
                            >
                                {t('save')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {confirmDelete && (
                <div
                    id="track-delete-confirm-backdrop"
                    className="fixed inset-0 z-[9999] flex items-center justify-center bg-black/70"
                >
                    <div
                        id="track-delete-confirm"
                        className="w-96 rounded-xl border border-white/10 bg-gray-800 p-6 text-center shadow-2xl"
                    >
                        <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-500/15 text-red-400">
                            <Trash2 size={28} />
                        </div>
                        <h3 className="mt-4 text-lg font-bold text-white">
                            {t('delete_track_title')}
                        </h3>
                        <p className="mt-2 text-sm text-gray-400">
                            {t('delete_confirm_prefix')} <span className="font-semibold text-gray-200">{confirmDelete.name}</span>{' '}
                            {t('delete_confirm_suffix', { count: confirmDelete.clips.length })}
                        </p>
                        <div className="mt-6 flex justify-center gap-3">
                            <button
                                type="button"
                                onClick={() => setConfirmDelete(null)}
                                className="rounded-lg border border-white/10 p-5 py-2 text-sm font-medium text-gray-300 transition hover:bg-white/5"
                            >
                                {t('cancel')}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    onDeleteTrack(confirmDelete.id);
                                    setConfirmDelete(null);
                                }}
                                className="rounded-lg bg-red-600 p-5 py-2 text-sm font-semibold text-white transition hover:bg-red-500"
                            >
                                {t('confirm')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
