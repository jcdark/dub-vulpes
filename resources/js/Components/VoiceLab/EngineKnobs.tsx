import {CircleHelp, RotateCcw, SlidersVertical} from 'lucide-react';
import {useState} from 'react';
import {useTranslation} from 'react-i18next';

/** Entrada do param_schema vindo da config/engines.php (por engine). */
export interface ParamSchemaEntry {
    key: string;
    type: 'int' | 'float';
    min: number;
    max: number;
    step: number;
}

interface EngineKnobsProps {
    engineId: string;
    schema: ParamSchemaEntry[];
    defaults: Record<string, number>;
    values: Record<string, number>;
    onChange: (key: string, value: number) => void;
    onReset: () => void;
}

/**
 * Knobs de inferência do motor ATIVO na tela Modificação de Voz — mesmo
 * visual do StsCalibrationPanel (sliders gerados do param_schema, com a
 * interrogação de ajuda por knob), mas 100% EFÊMERO: sem PATCH, sem
 * persistência — os valores vivem só no estado da página e morrem quando o
 * usuário sai (regra do dono, 18/11/2026). Os rótulos/ajudas reaproveitam
 * as chaves sts_calibration.* (já traduzidas nos 5 idiomas).
 */
export default function EngineKnobs({engineId, schema, defaults, values, onChange, onReset}: EngineKnobsProps) {
    // keyPrefix sts_calibration: params.<key>(_help) + restore/default_value
    const {t} = useTranslation('translation', {keyPrefix: 'sts_calibration'});
    const {t: tLab} = useTranslation('translation', {keyPrefix: 'voice_lab'});
    const [helpKey, setHelpKey] = useState<string | null>(null);

    if (schema.length === 0) {
        return null;
    }

    const hasOverrides = schema.some((entry) => {
        const value = values[entry.key];
        return value !== undefined && defaults[entry.key] !== undefined && value !== defaults[entry.key];
    });

    return (
        <div className="rounded-xl border border-white/10 bg-gray-900/50">
            <div className="flex items-center gap-2 px-3 py-2">
                <SlidersVertical size={14} className="shrink-0 text-sky-400"/>
                <span className="min-w-0 flex-1 truncate text-xs font-semibold uppercase tracking-wide text-gray-300">
                    {tLab('knobs_title')}
                </span>
                {hasOverrides && (
                    <button
                        type="button"
                        onClick={onReset}
                        className="flex shrink-0 items-center gap-1 rounded-md border border-white/10 px-2 py-1 text-[11px] text-gray-400 transition hover:bg-white/5 hover:text-white"
                        title={t('restore')}
                    >
                        <RotateCcw size={11}/>
                        {t('restore')}
                    </button>
                )}
            </div>

            <div className="grid grid-cols-1 gap-x-6 gap-y-2 border-t border-white/10 px-3 py-3 lg:grid-cols-2">
                {schema.map((entry) => {
                    const value = values[entry.key] ?? entry.min;
                    const isOverridden = defaults[entry.key] !== undefined && value !== defaults[entry.key];
                    const helpOpen = helpKey === entry.key;

                    return (
                        <div key={`${engineId}-${entry.key}`} className="block">
                            <span className="mb-1 flex items-baseline justify-between gap-2 text-xs">
                                <span className="flex min-w-0 items-center gap-1">
                                    <span className={`truncate ${isOverridden ? 'font-semibold text-sky-300' : 'text-gray-400'}`}>
                                        {t(`params.${entry.key}`)}
                                        {isOverridden && <span className="ml-1 text-[10px] text-sky-500">●</span>}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setHelpKey(helpOpen ? null : entry.key)}
                                        className={`shrink-0 rounded-full p-0.5 transition ${
                                            helpOpen ? 'text-sky-400' : 'text-gray-500 hover:bg-white/10 hover:text-gray-300'
                                        }`}
                                        title={t(`params.${entry.key}_help`)}
                                        aria-label={t(`params.${entry.key}_help`)}
                                    >
                                        <CircleHelp size={12}/>
                                    </button>
                                </span>
                                <span className="flex shrink-0 items-center gap-1">
                                    <input
                                        type="number"
                                        value={value}
                                        min={entry.min}
                                        max={entry.max}
                                        step={entry.step}
                                        onChange={(e) => {
                                            const parsed = Number(e.target.value);
                                            if (Number.isFinite(parsed)) {
                                                onChange(entry.key, Math.min(entry.max, Math.max(entry.min, parsed)));
                                            }
                                        }}
                                        className="w-16 rounded border border-white/10 bg-gray-900 px-1.5 py-0.5 text-right text-xs text-white focus:border-sky-400 focus:outline-none"
                                    />
                                    {defaults[entry.key] !== undefined && defaults[entry.key] !== value && (
                                        <span className="text-[10px] text-gray-600">
                                            {t('default_value', {value: defaults[entry.key]})}
                                        </span>
                                    )}
                                </span>
                            </span>
                            <input
                                type="range"
                                value={value}
                                min={entry.min}
                                max={entry.max}
                                step={entry.step}
                                onChange={(e) => onChange(entry.key, Number(e.target.value))}
                                className="h-1.5 w-full cursor-pointer accent-sky-500"
                            />
                            {helpOpen && (
                                <span className="mt-1.5 block rounded-md border border-white/10 bg-gray-900 px-2 py-1.5 text-[11px] leading-snug text-gray-400">
                                    {t(`params.${entry.key}_help`)}
                                </span>
                            )}
                        </div>
                    );
                })}

                <p className="col-span-full text-[11px] leading-snug text-gray-600">
                    {tLab('knobs_hint')}
                </p>
            </div>
        </div>
    );
}
