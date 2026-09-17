import type {MultimediaSettings} from '@/Components/Settings/settingsEnginesTypes';
import {useTranslation} from 'react-i18next';

/** Campos de compressão salvos nas preferências do usuário. */
export type MediaKey = 'video_codec' | 'video_container' | 'video_quality' | 'audio_codec' | 'audio_bitrate' | 'audio_sample_rate' | 'audio_bit_depth';

interface MultimediaSectionProps {
    media: {
        video_codec: string;
        video_container: string;
        video_quality: string;
        audio_codec: string;
        audio_bitrate: string;
        audio_sample_rate: number;
        audio_bit_depth: number;
    };
    multimedia?: MultimediaSettings;
    onSave: (key: MediaKey, value: string | number) => void;
    message: {ok: boolean; messageKey: string} | null;
    messageText?: string | null;
}

/**
 * Configurações → Multimídia: compressão de vídeo (1 pass por quantizador,
 * contêiner e qualidade) e de áudio (codec, bitrate, Hz e bits) usadas nas
 * exportações (Salvar Áudio / Salvar Vídeo do editor).
 */
export default function MultimediaSection({media, multimedia, onSave, message, messageText}: MultimediaSectionProps) {
    const {t} = useTranslation();

    const selectClass = 'mt-3 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none';

    const audioLossy = media.audio_codec === 'mp3' || media.audio_codec === 'aac';
    const audioLossless = media.audio_codec === 'flac' || media.audio_codec === 'wav';
    const mp4WithLossless = media.video_container === 'mp4' && audioLossless;

    return (
        <div className="space-y-6">
            {/* Vídeo */}
            <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                <h2 className="text-base font-semibold text-white">{t('settings.multimedia.video_title')}</h2>
                <p className="mt-1 text-sm text-gray-500">{t('settings.multimedia.video_description')}</p>

                <div className="mt-4 grid gap-4 md:grid-cols-3">
                    <div>
                        <label htmlFor="mm-video-codec" className="text-sm text-gray-300">
                            {t('settings.multimedia.video_codec')}
                        </label>
                        <select
                            id="mm-video-codec"
                            value={media.video_codec}
                            onChange={(e) => onSave('video_codec', e.target.value)}
                            className={`${selectClass} w-full`}
                        >
                            {Object.entries(multimedia?.video_codecs ?? {}).map(([value, label]) => (
                                <option key={value} value={value}>{label}</option>
                            ))}
                        </select>
                    </div>

                    <div>
                        <label htmlFor="mm-video-container" className="text-sm text-gray-300">
                            {t('settings.multimedia.video_container')}
                        </label>
                        <select
                            id="mm-video-container"
                            value={media.video_container}
                            onChange={(e) => onSave('video_container', e.target.value)}
                            className={`${selectClass} w-full`}
                        >
                            {Object.entries(multimedia?.video_containers ?? {}).map(([value, label]) => (
                                <option key={value} value={value}>{label}</option>
                            ))}
                        </select>
                    </div>

                    <div>
                        <label htmlFor="mm-video-quality" className="text-sm text-gray-300">
                            {t('settings.multimedia.video_quality')}
                        </label>
                        <select
                            id="mm-video-quality"
                            value={media.video_quality}
                            onChange={(e) => onSave('video_quality', e.target.value)}
                            className={`${selectClass} w-full`}
                        >
                            <option value="low">{t('settings.multimedia.quality_low')}</option>
                            <option value="normal">{t('settings.multimedia.quality_normal')}</option>
                            <option value="high">{t('settings.multimedia.quality_high')}</option>
                        </select>
                    </div>
                </div>

                <p className="mt-3 text-xs text-gray-500">{t('settings.multimedia.video_note')}</p>
                {multimedia?.nvenc_available && (
                    <p className="mt-1 text-xs text-emerald-400">{t('settings.multimedia.nvenc_available')}</p>
                )}
            </section>

            {/* Áudio */}
            <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                <h2 className="text-base font-semibold text-white">{t('settings.multimedia.audio_title')}</h2>
                <p className="mt-1 text-sm text-gray-500">{t('settings.multimedia.audio_description')}</p>

                <div className="mt-4 grid gap-4 md:grid-cols-4">
                    <div>
                        <label htmlFor="mm-audio-codec" className="text-sm text-gray-300">
                            {t('settings.multimedia.audio_codec')}
                        </label>
                        <select
                            id="mm-audio-codec"
                            value={media.audio_codec}
                            onChange={(e) => onSave('audio_codec', e.target.value)}
                            className={`${selectClass} w-full`}
                        >
                            {Object.entries(multimedia?.audio_codecs ?? {}).map(([value, label]) => (
                                <option key={value} value={value}>{label}</option>
                            ))}
                        </select>
                    </div>

                    {audioLossy && (
                        <div>
                            <label htmlFor="mm-audio-bitrate" className="text-sm text-gray-300">
                                {t('settings.multimedia.audio_bitrate')}
                            </label>
                            <select
                                id="mm-audio-bitrate"
                                value={media.audio_bitrate}
                                onChange={(e) => onSave('audio_bitrate', e.target.value)}
                                className={`${selectClass} w-full`}
                            >
                                {(multimedia?.audio_bitrates ?? []).map((value) => (
                                    <option key={value} value={value}>{value}</option>
                                ))}
                            </select>
                        </div>
                    )}

                    <div>
                        <label htmlFor="mm-audio-rate" className="text-sm text-gray-300">
                            {t('settings.multimedia.audio_sample_rate')}
                        </label>
                        <select
                            id="mm-audio-rate"
                            value={media.audio_sample_rate}
                            onChange={(e) => onSave('audio_sample_rate', Number(e.target.value))}
                            className={`${selectClass} w-full`}
                        >
                            {(multimedia?.audio_sample_rates ?? [44100, 48000]).map((value) => (
                                <option key={value} value={value}>{value} Hz</option>
                            ))}
                        </select>
                    </div>

                    {audioLossless && (
                        <div>
                            <label htmlFor="mm-audio-depth" className="text-sm text-gray-300">
                                {t('settings.multimedia.audio_bit_depth')}
                            </label>
                            <select
                                id="mm-audio-depth"
                                value={media.audio_bit_depth}
                                onChange={(e) => onSave('audio_bit_depth', Number(e.target.value))}
                                className={`${selectClass} w-full`}
                            >
                                {(multimedia?.audio_bit_depths ?? [16, 24]).map((value) => (
                                    <option key={value} value={value}>{value} bits</option>
                                ))}
                            </select>
                        </div>
                    )}
                </div>

                {mp4WithLossless && (
                    <p className="mt-3 rounded-md border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-300">
                        {t('settings.multimedia.mp4_lossless_warning')}
                    </p>
                )}

                {message && messageText && (
                    <p className={`mt-4 text-sm ${message.ok ? 'text-emerald-400' : 'text-red-400'}`}>
                        {messageText}
                    </p>
                )}
            </section>
        </div>
    );
}
