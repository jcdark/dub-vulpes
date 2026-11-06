import {CheckCircle2, Loader2} from 'lucide-react';
import {useState} from 'react';
import {useTranslation} from 'react-i18next';

/**
 * Opções do diálogo "Salvar áudio" (regra do dono, 06/11/2026).
 */
export interface AudioExportOptions {
    /** flac | wav | mp3 | m4a | mka */
    format: string;
    /** codec do contêiner (só o MKA deixa escolher; WAV usa bitDepth) */
    codec: string;
    sampleRate: number;
    bitrate: string;
    bitDepth: number;
    /** nome escolhido pelo usuário, SEM extensão */
    filename: string;
}

interface ExportAudioDialogProps {
    show: boolean;
    /** 'track' = uma faixa; 'mixdown' = todas as faixas em um arquivo */
    mode: 'track' | 'mixdown';
    defaultName: string;
    onCancel: () => void;
    onSave: (opts: AudioExportOptions) => void;
}

const FORMATS = [
    {id: 'flac', label: 'FLAC', ext: '.flac', lossy: false},
    {id: 'wav', label: 'WAV', ext: '.wav', lossy: false},
    {id: 'mp3', label: 'MP3', ext: '.mp3', lossy: true},
    {id: 'm4a', label: 'MP4', ext: '.m4a', lossy: true},
    {id: 'mka', label: 'MKA', ext: '.mka', lossy: true},
] as const;

const SAMPLE_RATES = [
    {value: 32000, label: '32 kHz'},
    {value: 44100, label: '44,1 kHz'},
    {value: 48000, label: '48 kHz'},
    {value: 96000, label: '96 kHz'},
];

const BITRATES = [
    {value: '96k', label: '96 kbps'},
    {value: '128k', label: '128 kbps'},
    {value: '192k', label: '192 kbps'},
    {value: '256k', label: '256 kbps'},
    {value: '320k', label: '320 kbps'},
];

/** Codecs aceitos pelo contêiner MKA (regra: escolha do usuário). */
const MKA_CODECS = [
    {value: 'aac', label: 'AAC (LC)'},
    {value: 'flac', label: 'FLAC'},
    {value: 'mp3', label: 'MP3 (LAME)'},
    {value: 'opus', label: 'Opus'},
];

const WAV_CODECS = [
    {value: '16', label: 'PCM 16 bits'},
    {value: '24', label: 'PCM 24 bits'},
];

export default function ExportAudioDialog({show, mode, defaultName, onCancel, onSave}: ExportAudioDialogProps) {
    const {t} = useTranslation();
    const [format, setFormat] = useState<string>('flac');
    const [mkaCodec, setMkaCodec] = useState('aac');
    const [wavDepth, setWavDepth] = useState('16');
    const [sampleRate, setSampleRate] = useState(48000);
    const [bitrate, setBitrate] = useState('192k');
    const [filename, setFilename] = useState(defaultName);

    if (!show) return;

    const formatSpec = FORMATS.find((f) => f.id === format) ?? FORMATS[0];
    const showBitrate = formatSpec.lossy && !(format === 'mka' && mkaCodec === 'flac');

    const submit = () => {
        onSave({
            format,
            codec: format === 'mka' ? mkaCodec : format,
            sampleRate,
            bitrate,
            bitDepth: Number(wavDepth),
            filename: filename.trim() || defaultName,
        });
    };

    const radioClass = 'flex cursor-pointer items-center gap-2 text-sm text-gray-300 transition hover:text-white';

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4">
            <div
                id="export-audio-dialog"
                className="w-full max-w-lg rounded-xl border border-white/10 bg-gray-900 p-6"
                onClick={(e) => e.stopPropagation()}
            >
                <h2 className="flex items-center gap-2 text-lg font-semibold text-white">
                    {t('editor.export_dialog.title_' + (mode === 'track' ? 'track' : 'mixdown'))}
                </h2>

                {/* Formato (contêiner) */}
                <div className="mt-5">
                    <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                        {t('editor.export_dialog.format')}
                    </span>
                    <div className="flex flex-wrap gap-4">
                        {FORMATS.map((f) => (
                            <label key={f.id} className={radioClass}>
                                <input
                                    type="radio"
                                    name="export-audio-format"
                                    checked={format === f.id}
                                    onChange={() => setFormat(f.id)}
                                    className="h-4 w-4 accent-sky-500"
                                />
                                {f.label}
                            </label>
                        ))}
                    </div>
                    <p className="mt-1.5 text-xs text-gray-500">
                        {t(`editor.export_dialog.desc_${format}`)}
                    </p>
                </div>

                {/* Codec (dependente do formato) */}
                <div className="mt-4">
                    <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                        {t('editor.export_dialog.codec')}
                    </span>
                    <div className="flex flex-wrap gap-4">
                        {format === 'mka' && MKA_CODECS.map((c) => (
                            <label key={c.value} className={radioClass}>
                                <input
                                    type="radio"
                                    name="export-audio-codec"
                                    checked={mkaCodec === c.value}
                                    onChange={() => setMkaCodec(c.value)}
                                    className="h-4 w-4 accent-sky-500"
                                />
                                {c.label}
                            </label>
                        ))}
                        {format === 'wav' && WAV_CODECS.map((c) => (
                            <label key={c.value} className={radioClass}>
                                <input
                                    type="radio"
                                    name="export-audio-codec"
                                    checked={wavDepth === c.value}
                                    onChange={() => setWavDepth(c.value)}
                                    className="h-4 w-4 accent-sky-500"
                                />
                                {c.label}
                            </label>
                        ))}
                        {(format === 'flac' || format === 'mp3' || format === 'm4a') && (
                            <span className="text-sm text-gray-400">
                                {t(`editor.export_dialog.codec_fixed_${format}`)}
                            </span>
                        )}
                    </div>
                </div>

                {/* kHz + kbps, na mesma linha */}
                <div className="mt-4 flex flex-wrap gap-6">
                    <div>
                        <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                            {t('editor.export_dialog.sample_rate')}
                        </span>
                        <select
                            id="export-audio-sample-rate"
                            value={sampleRate}
                            onChange={(e) => setSampleRate(Number(e.target.value))}
                            className="rounded-md border-gray-700 bg-gray-800 py-2 px-3 text-sm text-white focus:border-sky-500"
                        >
                            {SAMPLE_RATES.map((r) => (
                                <option key={r.value} value={r.value}>{r.label}</option>
                            ))}
                        </select>
                    </div>
                    {showBitrate && (
                        <div>
                            <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                                {t('editor.export_dialog.bitrate')}
                            </span>
                            <select
                                id="export-audio-bitrate"
                                value={bitrate}
                                onChange={(e) => setBitrate(e.target.value)}
                                className="rounded-md border-gray-700 bg-gray-800 py-2 px-3 text-sm text-white focus:border-sky-500"
                            >
                                {BITRATES.map((b) => (
                                    <option key={b.value} value={b.value}>{b.label}</option>
                                ))}
                            </select>
                        </div>
                    )}
                </div>

                {/* Nome do arquivo */}
                <div className="mt-4">
                    <span className="mb-2 block text-xs font-medium uppercase tracking-wide text-gray-500">
                        {t('editor.export_dialog.filename')}
                    </span>
                    <div className="flex items-center gap-2">
                        <input
                            id="export-audio-filename"
                            type="text"
                            value={filename}
                            onChange={(e) => setFilename(e.target.value)}
                            maxLength={180}
                            className="flex-1 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none"
                        />
                        <span className="text-sm font-medium text-gray-400">{formatSpec.ext}</span>
                    </div>
                    <p className="mt-1.5 text-xs text-gray-500">
                        {t('editor.export_dialog.filename_hint')}
                    </p>
                </div>

                {/* Ações */}
                <div className="mt-6 flex items-center justify-end gap-3 border-t border-white/10 pt-4">
                    <button
                        type="button"
                        onClick={onCancel}
                        className="rounded-md px-4 py-2 text-sm text-gray-400 transition hover:text-white"
                    >
                        {t('editor.export_dialog.cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={submit}
                        className="rounded-md bg-sky-500 px-6 py-2 text-sm font-semibold text-gray-950 transition hover:bg-sky-400"
                    >
                        {t('editor.export_dialog.save')}
                    </button>
                </div>
            </div>
        </div>
    );
}

/**
 * Tela de conversão (regra do dono): aparece ao salvar, avisa a conclusão
 * e some sozinha.
 */
export function ExportAudioProgress({stage, done}: {stage: boolean; done: boolean}) {
    const {t} = useTranslation();
    if (!stage) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4">
            <div
                id="export-audio-progress"
                className="flex w-full max-w-sm flex-col items-center gap-3 rounded-xl border border-white/10 bg-gray-900 p-8 text-center"
            >
                {done ? (
                    <>
                        <CheckCircle2 size={44} className="text-emerald-400" />
                        <p className="text-base font-semibold text-white">
                            {t('editor.export_dialog.done_title')}
                        </p>
                        <p className="text-sm text-gray-400">
                            {t('editor.export_dialog.done_hint')}
                        </p>
                    </>
                ) : (
                    <>
                        <Loader2 size={44} className="animate-spin text-sky-400" />
                        <p className="text-base font-semibold text-white">
                            {t('editor.export_dialog.converting_title')}
                        </p>
                        <p className="text-sm text-gray-400">
                            {t('editor.export_dialog.converting_hint')}
                        </p>
                    </>
                )}
            </div>
        </div>
    );
}
