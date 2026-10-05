import {Mic, Square, Trash2} from 'lucide-react';
import {Loader2} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';

/** Limite da gravação: 2 minutos (decisão do dono). */
const MAX_SECONDS = 120;

interface VoiceRecorderButtonProps {
    /** Chamado com o WAV mono 16-bit da gravação, pronto para o submit. */
    onRecorded: (file: File) => void;
}

/**
 * Gravação de voz por microfone para os modais de voz (Clonar, Nova Local e
 * Referência): MediaRecorder → decodeAudioData → WAV mono 16-bit — formato
 * aceito pelas três rotas de submit sem alterar validação de backend.
 * Para sozinha em MAX_SECONDS; erros aparecem inline (nada de diálogo
 * nativo). O nome do arquivo gravado fica visível alguns segundos como
 * confirmação — importante no Clonar Voz, que não lista os arquivos.
 */
export default function VoiceRecorderButton({onRecorded}: VoiceRecorderButtonProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'voice_recorder'});
    const [phase, setPhase] = useState<'idle' | 'recording' | 'processing'>('idle');
    const [elapsed, setElapsed] = useState(0);
    const [error, setError] = useState<string | null>(null);
    const [recordedName, setRecordedName] = useState<string | null>(null);

    const recorderRef = useRef<MediaRecorder | null>(null);
    const streamRef = useRef<MediaStream | null>(null);
    const chunksRef = useRef<Blob[]>([]);
    const timerRef = useRef<number | null>(null);
    // Parar sem entregar o áudio (descarte) — lido no onstop.
    const discardRef = useRef(false);
    const emitRef = useRef(onRecorded);
    emitRef.current = onRecorded;

    const teardown = () => {
        if (timerRef.current !== null) {
            window.clearInterval(timerRef.current);
            timerRef.current = null;
        }
        streamRef.current?.getTracks().forEach((track) => track.stop());
        streamRef.current = null;
        recorderRef.current = null;
    };

    // Desmontagem: soltar microfone e timers sem depender do fluxo normal.
    useEffect(() => teardown, []);

    const start = async () => {
        setError(null);
        setRecordedName(null);

        if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
            setError(t('error_unavailable'));
            return;
        }

        try {
            const stream = await navigator.mediaDevices.getUserMedia({audio: true});
            streamRef.current = stream;
            chunksRef.current = [];
            discardRef.current = false;

            const recorder = new MediaRecorder(stream);
            recorderRef.current = recorder;
            recorder.ondataavailable = (event) => {
                if (event.data.size > 0) chunksRef.current.push(event.data);
            };
            recorder.onstop = () => void finish();
            recorder.start();

            setElapsed(0);
            setPhase('recording');
            timerRef.current = window.setInterval(() => {
                setElapsed((seconds) => {
                    if (seconds + 1 >= MAX_SECONDS) {
                        stopRecording();
                        return MAX_SECONDS;
                    }
                    return seconds + 1;
                });
            }, 1000);
        } catch {
            teardown();
            setError(t('error_permission'));
        }
    };

    const stopRecording = () => {
        if (recorderRef.current?.state === 'recording') {
            recorderRef.current.stop();
        }
    };

    const discard = () => {
        discardRef.current = true;
        stopRecording();
    };

    const finish = async () => {
        teardown();

        const blob = new Blob(chunksRef.current, {
            type: recorderRef.current?.mimeType || 'audio/webm',
        });
        chunksRef.current = [];

        if (discardRef.current || blob.size === 0) {
            setPhase('idle');
            setElapsed(0);
            return;
        }

        setPhase('processing');
        try {
            const file = await blobToWavFile(blob);
            setRecordedName(file.name);
            emitRef.current(file);
        } catch {
            setError(t('error_process'));
        } finally {
            setPhase('idle');
            setElapsed(0);
        }
    };

    const formatTime = (seconds: number) =>
        `${Math.floor(seconds / 60).toString().padStart(2, '0')}:${(seconds % 60).toString().padStart(2, '0')}`;

    return (
        <div className="flex flex-col gap-1">
            <div className="flex items-center gap-1.5">
                {phase === 'idle' && (
                    <button
                        type="button"
                        onClick={() => void start()}
                        title={t('record')}
                        className="inline-flex h-full min-h-[42px] items-center justify-center gap-1.5 rounded-md border border-dashed border-white/15 px-3 text-sm text-gray-400 transition hover:border-sky-400/50 hover:text-sky-400"
                    >
                        <Mic size={16}/>
                        <span className="hidden sm:inline">{t('record')}</span>
                    </button>
                )}

                {phase === 'recording' && (
                    <>
                        <span
                            className="inline-flex h-full min-h-[42px] items-center gap-2 rounded-md border border-red-500/40 bg-red-500/5 px-3 text-sm text-red-300"
                            title={t('recording')}
                        >
                            <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-red-500"/>
                            {formatTime(elapsed)}/{formatTime(MAX_SECONDS)}
                        </span>
                        <button
                            type="button"
                            onClick={stopRecording}
                            title={t('stop')}
                            className="inline-flex h-full min-h-[42px] items-center justify-center rounded-md bg-sky-500 px-3 text-sm font-semibold text-gray-950 transition hover:bg-sky-400"
                        >
                            <Square size={14}/>
                        </button>
                        <button
                            type="button"
                            onClick={discard}
                            title={t('discard')}
                            className="inline-flex h-full min-h-[42px] items-center justify-center rounded-md border border-white/15 px-2.5 text-gray-400 transition hover:border-red-500/40 hover:text-red-300"
                        >
                            <Trash2 size={14}/>
                        </button>
                    </>
                )}

                {phase === 'processing' && (
                    <span className="inline-flex h-full min-h-[42px] items-center gap-2 rounded-md border border-white/15 px-3 text-sm text-gray-400">
                        <Loader2 size={14} className="animate-spin"/>
                        {t('processing')}
                    </span>
                )}
            </div>

            {recordedName && phase === 'idle' && !error && (
                <span className="text-xs text-emerald-400">✓ {recordedName}</span>
            )}
            {error && <span className="text-xs text-red-400">{error}</span>}
        </div>
    );
}

/** Decodifica qualquer formato que o navegador grave e devolve WAV mono. */
async function blobToWavFile(blob: Blob): Promise<File> {
    const AudioContextCtor = window.AudioContext
        ?? (window as unknown as {webkitAudioContext?: typeof AudioContext}).webkitAudioContext;
    if (!AudioContextCtor) throw new Error('AudioContext unavailable');

    const context = new AudioContextCtor();
    try {
        const decoded = await context.decodeAudioData(await blob.arrayBuffer());
        return encodeWavFile(decoded);
    } finally {
        void context.close();
    }
}

/** WAV PCM 16-bit mono (downmix das faixas) — RIFF padrão de 44 bytes. */
function encodeWavFile(buffer: AudioBuffer): File {
    const length = buffer.length;
    const sampleRate = buffer.sampleRate;
    const mono = new Float32Array(length);

    for (let channel = 0; channel < buffer.numberOfChannels; channel++) {
        const data = buffer.getChannelData(channel);
        for (let i = 0; i < length; i++) {
            mono[i] += data[i] / buffer.numberOfChannels;
        }
    }

    const dataSize = length * 2;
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
    for (let i = 0; i < length; i++, offset += 2) {
        const sample = Math.max(-1, Math.min(1, mono[i]));
        view.setInt16(offset, sample < 0 ? sample * 0x8000 : sample * 0x7FFF, true);
    }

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

    return new File([view.buffer], `gravacao-${stamp}.wav`, {type: 'audio/wav'});
}
