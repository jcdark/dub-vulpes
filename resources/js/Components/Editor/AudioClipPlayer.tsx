import {memo, useCallback} from 'react';
import type {AudioRegistryEntry} from '@/Components/Editor/editorTypes';
import type {TrackData} from '@/Components/Editor/Timeline';

interface AudioClipPlayerProps {
    track: TrackData;
    clip: TrackData['clips'][number];
    register: (key: string, entry: AudioRegistryEntry) => void;
    unregister: (key: string) => void;
    attachEvents: (el: HTMLAudioElement) => void;
}

/**
 * Elemento <audio> isolado em componente memoizado: um ref callback inline
 * no Editor é recriado a cada render (o playhead atualiza o state ~60fps),
 * e o React então desanexa/reatacha o ref — o caminho de detach pausava o
 * elemento dezenas de vezes por segundo (causa das mini-pausas no play).
 * Aqui o ref é estável e o componente só re-renderiza quando track/clip
 * mudam de identidade.
 */
const AudioClipPlayer = memo(function AudioClipPlayer({
    track,
    clip,
    register,
    unregister,
    attachEvents,
}: AudioClipPlayerProps) {
    const key = `${track.id}-${clip.id}`;

    const ref = useCallback(
        (el: HTMLAudioElement | null) => {
            if (el) {
                register(key, { el, clip, track });
                attachEvents(el);
            } else {
                unregister(key);
            }
        },
        [key, clip, track, register, unregister, attachEvents],
    );

    return (
        <audio ref={ref} src={`/storage/${clip.media_path}`} preload="auto" />
    );
});

export default AudioClipPlayer;
