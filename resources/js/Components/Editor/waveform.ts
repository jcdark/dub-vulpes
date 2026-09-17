/**
 * Análise de waveform real: decodifica o áudio via Web Audio API e
 * computa o pico de amplitude por bucket de tempo. O resultado é
 * cacheado por URL (mesmo arquivo compartilhado por vários clips,
 * ex: após um split) para não decodificar duas vezes.
 */

import i18n from '@/i18n';

export interface AudioPeaks {
    duration: number; // duração em segundos
    peaks: Float32Array; // pico de amplitude (0-1) por bucket
    bucketsPerSecond: number;
}

const BUCKETS_PER_SECOND = 100; // resolução da análise
const cache = new Map<string, Promise<AudioPeaks>>();

let audioContext: AudioContext | null = null;
function getContext(): AudioContext {
    if (!audioContext) {
        const Ctor = window.AudioContext
            ?? (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
        audioContext = new Ctor();
    }
    return audioContext;
}

export function getAudioPeaks(url: string): Promise<AudioPeaks> {
    const cached = cache.get(url);
    if (cached) return cached;

    const promise = (async (): Promise<AudioPeaks> => {
        const response = await fetch(url);
        if (!response.ok) throw new Error(i18n.t('waveform.load_failed', {url}));
        const buffer = await response.arrayBuffer();
        const audio = await getContext().decodeAudioData(buffer);

        const data0 = audio.getChannelData(0);
        const data1 = audio.numberOfChannels > 1 ? audio.getChannelData(1) : null;

        const buckets = Math.max(1, Math.ceil(audio.duration * BUCKETS_PER_SECOND));
        const peaks = new Float32Array(buckets);
        const samplesPerBucket = audio.length / buckets;

        for (let i = 0; i < buckets; i++) {
            const start = Math.floor(i * samplesPerBucket);
            const end = Math.min(audio.length, Math.floor((i + 1) * samplesPerBucket));
            let max = 0;
            for (let s = start; s < end; s++) {
                const v = data1
                    ? Math.max(Math.abs(data0[s]), Math.abs(data1[s]))
                    : Math.abs(data0[s]);
                if (v > max) max = v;
            }
            peaks[i] = max;
        }

        return { duration: audio.duration, peaks, bucketsPerSecond: BUCKETS_PER_SECOND };
    })();

    cache.set(url, promise);
    // Em caso de falha, remove do cache para permitir nova tentativa
    promise.catch(() => cache.delete(url));
    return promise;
}
