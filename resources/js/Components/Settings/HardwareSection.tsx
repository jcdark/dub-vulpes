import type {GpuInfo, HardwareSettings} from '@/Components/Settings/settingsEnginesTypes';
import axios from 'axios';
import {useEffect, useState} from 'react';
import {useTranslation} from 'react-i18next';

interface HardwareSectionProps {
    hardware: HardwareSettings;
}

const gb = (mb: number): string => `${(mb / 1024).toFixed(1).replace('.', ',')} GB`;

/**
 * Configurações → Hardware: escolha da GPU principal da máquina. A política
 * vive em storage/app/gpu-policy.json (arquivo de máquina, lido pelo runner
 * a cada carga de modelo — trocar aqui não exige reinício). Com UMA GPU ela
 * é a principal incondicionalmente (centro da aplicação, sem troca); com
 * 2+, as demais viram apoio de VRAM: só recebem um modelo quando a
 * principal não comportar o próximo carregamento.
 */
export default function HardwareSection({hardware}: HardwareSectionProps) {
    const {t} = useTranslation();
    const [gpus, setGpus] = useState<GpuInfo[]>(hardware.gpus);
    const [primary, setPrimary] = useState<string>(
        hardware.primary_gpu === null || hardware.primary_gpu === undefined ? 'auto' : String(hardware.primary_gpu),
    );
    const [message, setMessage] = useState<{ok: boolean; messageKey: string} | null>(null);
    const [error, setError] = useState<string | null>(null);

    // VRAM ao vivo (hardware.status — mesmo polling do Dashboard; nvidia-smi
    // tem cache de 5s no backend). Garante index em cada linha: sem ele o
    // select enviaria "undefined" e a validação recusaria ("GPU inválida")
    useEffect(() => {
        let active = true;
        const load = () =>
            axios
                .get(route('hardware.status'))
                .then(({data}) => {
                    if (active) {
                        setGpus((data?.gpus ?? []).map((gpu: GpuInfo, i: number) => ({index: i, ...gpu})));
                    }
                })
                .catch(() => {});

        void load();
        const timer = window.setInterval(load, 5000);

        return () => {
            active = false;
            window.clearInterval(timer);
        };
    }, []);

    const save = (value: string) => {
        setPrimary(value);
        setMessage(null);
        setError(null);
        axios
            .patch(route('settings.engines.hardware'), {primary_gpu: value})
            .then(() => setMessage({ok: true, messageKey: 'settings.hardware.saved'}))
            .catch((err) => {
                const data = err?.response?.data;
                // Erros do backend chegam como message_key (traduz no idioma
                // corrente) ou texto cru (validação/erro inesperado)
                setError(
                    data?.message_key
                        ? t(data.message_key)
                        : String(data?.message ?? t('settings.operation_failed')),
                );
                setMessage({ok: false, messageKey: ''});
            });
    };

    const selectClass = 'mt-3 rounded-md border border-white/10 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-400 focus:outline-none';

    if (gpus.length === 0) {
        return (
            <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
                <h2 className="text-base font-semibold text-white">{t('settings.hardware.title')}</h2>
                <p className="mt-1 text-sm text-gray-500">{t('settings.hardware.description')}</p>
                <p className="mt-4 rounded-md border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-300">
                    {t('settings.hardware.no_gpu')}
                </p>
            </section>
        );
    }

    const supportedLabel = (gpu: GpuInfo): string | null => {
        if (gpu.supported === false) return t('settings.hardware.unsupported');
        if (gpu.supported === true) return t('settings.hardware.supported');

        return null;
    };

    const single = gpus.length === 1;

    return (
        <section className="rounded-2xl border border-white/10 bg-gray-900/50 p-6">
            <h2 className="text-base font-semibold text-white">{t('settings.hardware.title')}</h2>
            <p className="mt-1 text-sm text-gray-500">{t('settings.hardware.description')}</p>

            {single ? (
                <>
                    <div className="mt-4 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-300">
                        {t('settings.hardware.single_detected', {
                            name: gpus[0].name,
                            vram: gb(gpus[0].vram_total_mb),
                        })}
                    </div>
                    <p className="mt-2 text-xs text-gray-500">{t('settings.hardware.single_note')}</p>
                </>
            ) : (
                <>
                    <label htmlFor="hw-primary-gpu" className="mt-4 block text-sm text-gray-300">
                        {t('settings.hardware.primary_gpu_label')}
                    </label>
                    <select
                        id="hw-primary-gpu"
                        value={primary}
                        onChange={(e) => save(e.target.value)}
                        className={selectClass}
                    >
                        <option value="auto">{t('settings.hardware.auto')}</option>
                        {gpus.map((gpu) => (
                            <option key={gpu.index} value={String(gpu.index)}>
                                {t('settings.hardware.gpu_option', {
                                    index: gpu.index,
                                    name: gpu.name,
                                    vram: gb(gpu.vram_total_mb),
                                })}
                            </option>
                        ))}
                    </select>

                    {/* Marcador de compatibilidade + VRAM livre das GPUs */}
                    <div className="mt-3 space-y-1">
                        {gpus.map((gpu) => {
                            const badge = supportedLabel(gpu);
                            return (
                                <p key={gpu.index} className="text-xs text-gray-500">
                                    {t('settings.hardware.gpu_option', {
                                        index: gpu.index,
                                        name: gpu.name,
                                        vram: gb(gpu.vram_total_mb),
                                    })}
                                    {' — '}
                                    {typeof gpu.free_mb === 'number'
                                        ? t('settings.hardware.free_vram', {vram: gb(gpu.free_mb)})
                                        : t('settings.hardware.runner_off_vram')}
                                    {badge && (
                                        <span className={gpu.supported === false ? 'text-amber-400' : 'text-emerald-400'}>
                                            {' · '}
                                            {badge}
                                        </span>
                                    )}
                                    {String(gpu.index) === primary && (
                                        <span className="text-sky-400"> · {t('settings.hardware.primary_badge')}</span>
                                    )}
                                </p>
                            );
                        })}
                    </div>

                    <p className="mt-3 text-xs text-gray-500">
                        {t('settings.hardware.secondary_note', {
                            gpus: gpus
                                .filter((gpu) => String(gpu.index) !== primary)
                                .map((gpu) => `GPU ${gpu.index} (${gpu.name})`)
                                .join(', '),
                        })}
                    </p>
                </>
            )}

            <p className="mt-3 text-xs text-gray-500">{t('settings.hardware.reload_note')}</p>

            {message && !error && (
                <p className={`mt-4 text-sm ${message.ok ? 'text-emerald-400' : 'text-red-400'}`}>
                    {t(message.messageKey)}
                </p>
            )}
            {message && error && <p className="mt-4 text-sm text-red-400">{error}</p>}
        </section>
    );
}
