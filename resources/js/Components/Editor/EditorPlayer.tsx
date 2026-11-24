import InputError from '@/Components/InputError';
import PrimaryButton from '@/Components/PrimaryButton';
import {formatTimeWithMs, type TimelineMarkerData} from '@/Components/Editor/editorTypes';
import {Bookmark, Film, Maximize2, Minimize2, Pause, Play, Trash2, Upload} from 'lucide-react';
import {useState, type ChangeEvent, type ReactNode, type RefObject} from 'react';
import {useTranslation} from 'react-i18next';

interface EditorPlayerProps {
    videoRef: RefObject<HTMLVideoElement | null>;
    /** Elementos <audio> dos clips (renderizados acima do player). */
    children?: ReactNode;
    chapter: {
        video_url: string | null;
        duration_seconds: number;
    };
    currentTime: number;
    /** Fim do conteúdo (máx entre vídeo e último clip) — total do transporte. */
    duration: number;
    isPlaying: boolean;
    /** Marcadores do capítulo — lista no transporte (pedido do dono, 22/11/2026). */
    markers?: TimelineMarkerData[];
    /** Clique num marcador da lista: seek + centraliza a timeline. */
    onSeekMarker?: (time: number) => void;
    /** Legenda ativa no playhead (exibida sobre o vídeo). */
    activeSubtitle: string | null;
    uploading: boolean;
    videoError?: string;
    fileInputRef: RefObject<HTMLInputElement | null>;
    onSelectVideo: (e: ChangeEvent<HTMLInputElement>) => void;
    onTogglePlay: () => void;
    onRemoveVideo: () => void;
}

/**
 * Player do editor: vídeo-guia (mudo) com overlay da legenda ativa,
 * placeholder de upload quando não há vídeo e barra de transporte
 * (play/pause, tempo, remover vídeo).
 */
export default function EditorPlayer({
    videoRef,
    children,
    chapter,
    currentTime,
    duration,
    isPlaying,
    markers = [],
    onSeekMarker,
    activeSubtitle,
    uploading,
    videoError,
    fileInputRef,
    onSelectVideo,
    onTogglePlay,
    onRemoveVideo,
}: EditorPlayerProps) {
    const {t} = useTranslation();
    const hasVideo = Boolean(chapter.video_url);

    // Vídeo compacto: player ocupa menos da tela, sobra espaço para a
    // timeline (persistido entre sessões)
    const [compact, setCompact] = useState(() => localStorage.getItem('fishdub.editor.videoCompact') === '1');
    const toggleCompact = () => {
        setCompact((v) => {
            localStorage.setItem('fishdub.editor.videoCompact', v ? '0' : '1');
            return !v;
        });
    };

    // Aspect ratio real do vídeo (lido do arquivo): dimensiona a caixa do
    // player. Limites percentuais de max-height/max-width num wrapper de
    // altura auto não resolvem (percentual cíclico) — o vídeo ficava na
    // largura intrínseca e o container cortava. Com aspect-ratio explícito
    // a caixa acompanha o vídeo e o object-contain garante imagem inteira.
    const [aspect, setAspect] = useState<number | null>(null);

    // Lista de marcadores do transporte (dropdown acima do botão)
    const [markersOpen, setMarkersOpen] = useState(false);

    return (
        <div id="player-section" className={`flex shrink-0 flex-col ${compact ? 'h-[28vh]' : 'h-[45vh]'}`}>
            {children}
            <div id="player-container" className="relative flex min-h-0 flex-1 items-center justify-center overflow-hidden bg-black p-4">
                {hasVideo ? (
                    <div
                        id="player-video-wrapper"
                        className="relative flex items-center justify-center"
                        style={{height: '100%', ...(aspect ? {aspectRatio: String(aspect), maxWidth: '100%'} : {})}}
                    >
                        <video
                            ref={videoRef}
                            key={chapter.video_url ?? undefined}
                            src={chapter.video_url ?? undefined}
                            controls={false}
                            muted
                            className="h-full max-h-full w-full rounded-lg object-contain shadow-2xl"
                            onLoadedMetadata={(e) => {
                                const {videoWidth, videoHeight} = e.currentTarget;
                                if (videoWidth > 0 && videoHeight > 0) {
                                    setAspect(videoWidth / videoHeight);
                                }
                                // duração oficial vem de chapter.duration_seconds (salvo no upload)
                            }}
                            onClick={onTogglePlay}
                        />
                        {activeSubtitle && (
                            <div
                                id="player-subtitle-overlay"
                                style={{
                                    position: 'absolute',
                                    inset: 0,
                                    padding: 20,
                                    backgroundColor: 'transparent',
                                    pointerEvents: 'none',
                                    display: 'flex',
                                    flexDirection: 'column',
                                    justifyContent: 'flex-end',
                                    alignItems: 'center',
                                }}
                            >
                                <span
                                    className="rounded px-3 py-1 text-center text-lg font-medium text-white"
                                    style={{
                                        maxWidth: '100%',
                                        textShadow: `
                                          -2px -2px 0 #000,  2px -2px 0 #000, -2px  2px 0 #000,  2px  2px 0 #000,
                                          -2px  0px 0 #000,  2px  0px 0 #000,  0px -2px 0 #000,  0px  2px 0 #000
                                        `
                                    }}
                                >
                                    {activeSubtitle}
                                </span>
                            </div>
                        )}
                    </div>
                ) : (
                    <div id="player-upload-placeholder" className="flex h-full max-h-[460px] w-full max-w-2xl flex-col items-center justify-center gap-4 rounded-2xl border-2 border-dashed border-white/10 bg-gray-900/50 text-center">
                        <Film size={48} className="text-gray-600" />
                        <p className="text-sm text-gray-400">
                            {t('editor.player.no_video')}
                        </p>
                        <PrimaryButton
                            disabled={uploading}
                            onClick={() => fileInputRef.current?.click()}
                        >
                            <Upload size={16} className="mr-2" />
                            {uploading ? t('editor.player.uploading') : t('editor.player.upload_video')}
                        </PrimaryButton>
                        <InputError message={videoError} />
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept="video/mp4,video/x-matroska,.mkv,.mp4"
                            className="hidden"
                            onChange={onSelectVideo}
                        />
                    </div>
                )}
            </div>

            {/* Barra de transporte — sempre visível: a timeline toca mesmo
            sem vídeo (pedido do dono, 24/11/2026) */}
            <div id="player-transport" className="flex h-12 shrink-0 items-center gap-3 border-t border-white/10 bg-gray-900 px-4">
                    <button
                        onClick={onTogglePlay}
                        className="flex h-9 w-9 items-center justify-center rounded-full bg-sky-500 text-gray-950 transition hover:bg-sky-400"
                        title={isPlaying ? t('editor.transport.pause_tooltip') : t('editor.transport.play_tooltip')}
                    >
                        {isPlaying ? <Pause size={18} /> : <Play size={18} className="ml-0.5" />}
                    </button>

                    {/* H:mm:ss.mss sempre com horas (pedido do dono, 20/11/2026) */}
                    <span className="text-xs tabular-nums text-gray-400">
                        {formatTimeWithMs(currentTime)} / {formatTimeWithMs(duration)}
                    </span>

                    {hasVideo && (
                        <button
                            onClick={toggleCompact}
                            className="flex h-8 w-8 items-center justify-center rounded-md text-gray-400 transition hover:bg-white/10 hover:text-white"
                            title={compact ? t('editor.player.expand_video') : t('editor.player.reduce_video')}
                        >
                            {compact ? <Maximize2 size={15} /> : <Minimize2 size={15} />}
                        </button>
                    )}

                    {/* Lista de marcadores (pedido do dono, 22/11/2026): nome +
                    tempo; o clique leva a timeline até o ponto salvo */}
                    <div className="ml-auto relative">
                        <button
                            id="player-markers-button"
                            onClick={() => setMarkersOpen((v) => !v)}
                            className="flex items-center gap-1 rounded-md px-3 py-1.5 text-xs text-blue-300 transition hover:bg-blue-500/10"
                            title={t('editor.player.markers_title')}
                        >
                            <Bookmark size={14} />
                            {t('editor.player.markers_label')}
                        </button>
                        {markersOpen && (
                            <>
                                <div className="fixed inset-0 z-[60]" onClick={() => setMarkersOpen(false)} />
                                <div
                                    id="player-markers-list"
                                    className="absolute bottom-full right-0 z-[61] mb-2 w-72 overflow-hidden rounded-lg border border-white/10 bg-gray-900 shadow-2xl"
                                >
                                    {markers.length === 0 ? (
                                        <p className="px-4 py-3 text-xs text-gray-500">
                                            {t('editor.player.markers_empty')}
                                        </p>
                                    ) : (
                                        <ul className="max-h-56 overflow-y-auto">
                                            {markers.map((marker) => (
                                                <li key={marker.id}>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            onSeekMarker?.(marker.time);
                                                            setMarkersOpen(false);
                                                        }}
                                                        className="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm transition hover:bg-white/5"
                                                    >
                                                        <Bookmark size={13} className="shrink-0 text-blue-400" />
                                                        <span className="min-w-0 flex-1 truncate text-gray-200">
                                                            {marker.name}
                                                        </span>
                                                        <span className="shrink-0 text-xs tabular-nums text-gray-500">
                                                            {formatTimeWithMs(marker.time)}
                                                        </span>
                                                    </button>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            </>
                        )}
                    </div>

                    {hasVideo && (
                        <button
                            onClick={onRemoveVideo}
                            className="flex items-center gap-1 rounded-md px-3 py-1.5 text-xs text-red-400 transition hover:bg-red-500/10"
                            title={t('editor.transport.remove_video_tooltip')}
                        >
                            <Trash2 size={14} />
                            {t('editor.transport.remove_video')}
                        </button>
                    )}
            </div>
        </div>
    );
}
