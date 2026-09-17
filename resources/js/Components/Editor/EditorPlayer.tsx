import InputError from '@/Components/InputError';
import PrimaryButton from '@/Components/PrimaryButton';
import {formatTime} from '@/Components/Editor/editorTypes';
import {Film, Pause, Play, Trash2, Upload} from 'lucide-react';
import type {ChangeEvent, ReactNode, RefObject} from 'react';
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
    duration: number;
    isPlaying: boolean;
    /** Legenda ativa no playhead (exibida sobre o vídeo). */
    activeSubtitle: string | null;
    uploading: boolean;
    videoError?: string;
    fileInputRef: RefObject<HTMLInputElement | null>;
    onSelectVideo: (e: ChangeEvent<HTMLInputElement>) => void;
    onTogglePlay: () => void;
    onPlay: () => void;
    onPause: () => void;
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
    activeSubtitle,
    uploading,
    videoError,
    fileInputRef,
    onSelectVideo,
    onTogglePlay,
    onPlay,
    onPause,
    onRemoveVideo,
}: EditorPlayerProps) {
    const {t} = useTranslation();
    const hasVideo = Boolean(chapter.video_url);

    return (
        <div id="player-section" className="flex shrink-0 flex-col">
            {children}
            <div id="player-container" className="relative flex flex-1 items-center justify-center overflow-hidden bg-black p-4">
                {hasVideo ? (
                    <div id="player-video-wrapper" className="relative">
                        <video
                            ref={videoRef}
                            key={chapter.video_url ?? undefined}
                            src={chapter.video_url ?? undefined}
                            controls={false}
                            muted
                            width={800}
                            height={600}
                            className="rounded-lg shadow-2xl"
                            onLoadedMetadata={() => {
                                // duração oficial vem de chapter.duration_seconds (salvo no upload)
                            }}
                            onPlay={onPlay}
                            onPause={onPause}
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
                    <div id="player-upload-placeholder" style={{ width: 640, height: 460 }} className="flex flex-col items-center justify-center gap-4 rounded-2xl border-2 border-dashed border-white/10 bg-gray-900/50 text-center">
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

            {/* Barra de transporte */}
            {hasVideo && (
                <div id="player-transport" className="flex h-12 shrink-0 items-center gap-3 border-t border-white/10 bg-gray-900 px-4">
                    <button
                        onClick={onTogglePlay}
                        className="flex h-9 w-9 items-center justify-center rounded-full bg-sky-500 text-gray-950 transition hover:bg-sky-400"
                        title={isPlaying ? t('editor.transport.pause_tooltip') : t('editor.transport.play_tooltip')}
                    >
                        {isPlaying ? <Pause size={18} /> : <Play size={18} className="ml-0.5" />}
                    </button>

                    <span className="text-xs tabular-nums text-gray-400">
                        {formatTime(currentTime)} / {formatTime(duration)}
                    </span>

                    <button
                        onClick={onRemoveVideo}
                        className="ml-auto flex items-center gap-1 rounded-md px-3 py-1.5 text-xs text-red-400 transition hover:bg-red-500/10"
                        title={t('editor.transport.remove_video_tooltip')}
                    >
                        <Trash2 size={14} />
                        {t('editor.transport.remove_video')}
                    </button>
                </div>
            )}
        </div>
    );
}
