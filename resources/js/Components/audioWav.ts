/**
 * Utilitários de áudio no navegador: decodificação → WAV PCM 16-bit mono
 * (RIFF de 44 bytes). Usado pelo gravador de voz (VoiceRecorderButton).
 */

type AudioContextCtor = typeof AudioContext;

function audioContext(): AudioContext {
    const Ctor = window.AudioContext
        ?? (window as unknown as {webkitAudioContext?: AudioContextCtor}).webkitAudioContext;
    if (!Ctor) throw new Error('AudioContext unavailable');
    return new Ctor();
}

/** Decodifica qualquer formato que o navegador suporte em AudioBuffer. */
async function decode(blob: Blob): Promise<AudioBuffer> {
    const context = audioContext();
    try {
        return await context.decodeAudioData(await blob.arrayBuffer());
    } finally {
        void context.close();
    }
}

/** Downmix das faixas para mono (Float32). */
function mixdown(buffer: AudioBuffer): Float32Array {
    const mono = new Float32Array(buffer.length);
    for (let channel = 0; channel < buffer.numberOfChannels; channel++) {
        const data = buffer.getChannelData(channel);
        for (let i = 0; i < buffer.length; i++) {
            mono[i] += data[i] / buffer.numberOfChannels;
        }
    }
    return mono;
}

/** WAV PCM 16-bit mono — RIFF padrão de 44 bytes. */
function encodeWav(mono: Float32Array, sampleRate: number, fileName: string): File {
    const dataSize = mono.length * 2;
    const view = new DataView(new ArrayBuffer(44 + dataSize));
    const writeString = (offset: number, value: string) => {
        for (let i = 0; i < value.length; i++) view.setUint8(offset + i, value.charCodeAt(i));
    };

    writeString(0, 'RIFF');
    view.setUint32(4, 36 + dataSize, true);
    writeString(8, 'WAVE');
    writeString(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, 1, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * 2, true);
    view.setUint16(32, 2, true);
    view.setUint16(34, 16, true);
    writeString(36, 'data');
    view.setUint32(40, dataSize, true);

    let offset = 44;
    for (let i = 0; i < mono.length; i++, offset += 2) {
        const sample = Math.max(-1, Math.min(1, mono[i]));
        view.setInt16(offset, sample < 0 ? sample * 0x8000 : sample * 0x7FFF, true);
    }

    return new File([view.buffer], fileName, {type: 'audio/wav'});
}

/** Nome com carimbo de tempo usado pelo gravador (gravacao-AAAAMMDD-HHMMSS). */
export function recordingFileName(): string {
    const now = new Date();
    const stamp = [
        now.getFullYear(),
        (now.getMonth() + 1).toString().padStart(2, '0'),
        now.getDate().toString().padStart(2, '0'),
    ].join('')
        + '-'
        + [now.getHours(), now.getMinutes(), now.getSeconds()]
            .map((n) => n.toString().padStart(2, '0'))
            .join('');

    return `gravacao-${stamp}.wav`;
}

/** Decodifica qualquer formato que o navegador grave e devolve WAV mono. */
export async function blobToWavFile(blob: Blob, fileName = recordingFileName()): Promise<File> {
    const buffer = await decode(blob);
    return encodeWav(mixdown(buffer), buffer.sampleRate, fileName);
}
