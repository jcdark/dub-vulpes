import {Loader2, RotateCcw, SlidersHorizontal, SlidersVertical} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import axios from 'axios';
import {useTranslation} from 'react-i18next';
import {appAlert, appConfirm} from '@/Components/Dialog';

/** Entrada do param_schema vindo da config/engines.php (por engine). */
interface ParamSchemaEntry {
    key: string;
    type: 'int' | 'float';
    min: number;
    max: number;
    step: number;
}

interface StsEngineParams {
    label: string;
    schema: ParamSchemaEntry[];
    defaults: Record<string, number>;
    overrides: Record<string, number>;
    params: Record<string, number>;
}

interface StsParamsResponse {
    engines: Record<string, StsEngineParams>;
    default: string | null;
}

/**
 * Calibração de inferência STS (pedido do dono, 16/11/2026): abaixo da voz
 * de referência da track, sliders dos parâmetros de CADA engine (Seed-VC V2
 * × Chatterbox VC). Salvamento automático com debounce — a última
 * configuração usada fica sempre guardada e é a que os jobs de geração usam.
 */
export default function StsCalibrationPanel({show}: {show: boolean}) {
    const {t} = useTranslation('translation', {keyPrefix: 'sts_calibration'});

    const [engines, setEngines] = useState<Record<string, StsEngineParams> | null>(null);
    const [engine, setEngine] = useState<string | null>(null);
    const [values, setValues] = useState<Record<string, number>>({});
    const [overrides, setOverrides] = useState<Record<string, number>>({});
    const [saveState, setSaveState] = useState<'idle' | 'saving' | 'saved' | 'error'>('idle');
    const [expanded, setExpanded] = useState(true);

    const debounceRef = useRef<number | null>(null);
    const engineRef = useRef<string | null>(null);

    // Carrega schema + valores salvos ao abrir o modal (show controla)
    useEffect(() => {
        if (!show) return;

        setEngines(null);
        setEngine(null);
        setValues({});
        setSaveState('idle');

        axios
            .get(route('settings.engines.sts-params'))
            .then(({data}: {data: StsParamsResponse}) => {
                const list = data?.engines ?? {};
                setEngines(list);
                // Seleção inicial: a engine STS default do usuário
                const initial = data.default && list[data.default] ? data.default : Object.keys(list)[0] ?? null;
                engineRef.current = initial;
                setEngine(initial);
                if (initial && list[initial]) {
                    setValues({...list[initial].params});
                    setOverrides({...list[initial].overrides});
                }
            })
            .catch(() => setEngines({}));
    }, [show]);

    /** Persiste os valores correntes da engine ativa. */
    const persist = (target: string, next: Record<string, number>) => {
        setSaveState('saving');
        axios
            .patch(route('settings.engines.sts-params.save', target), {params: next})
            .then(() => setSaveState('saved'))
            .catch(() => {
                setSaveState('error');
                void appAlert(t('save_error'), {danger: true});
            });
    };

    /** Agenda o save com debounce (600 ms) — digitação/movimento do slider. */
    const scheduleSave = (target: string, next: Record<string, number>) => {
        if (debounceRef.current !== null) window.clearTimeout(debounceRef.current);
        setSaveState('saving');
        debounceRef.current = window.setTimeout(() => persist(target, next), 600);
    };

    const updateValue = (key: string, raw: number) => {
        const current = engineRef.current;
        if (!current || !engines?.[current]) return;

        const entry = engines[current].schema.find((item) => item.key === key);
        if (!entry) return;

        // Clamp nos limites do schema (o endpoint também clampa)
        const clamped = Math.min(entry.max, Math.max(entry.min, raw));

        const next = {...values, [key]: clamped};
        engineRef.current = current;
        setValues(next);
        setOverrides({...overrides, [key]: clamped});
        scheduleSave(current, next);
    };

    /** Volta aos padrões da config: descarta os overrides da engine. */
    const restoreDefaults = async () => {
        const current = engineRef.current;
        if (!current) return;

        const confirmed = await appConfirm(t('restore_confirm'), {danger: false});
        if (!confirmed) return;

        if (debounceRef.current !== null) window.clearTimeout(debounceRef.current);

        try {
            const {data} = await axios.delete(route('settings.engines.sts-params.reset', current));
            setOverrides({});
            setValues({...data.params});
            setSaveState('saved');
        } catch {
            setSaveState('error');
            void appAlert(t('save_error'), {danger: true});
        }
    };

    // Troca de engine: carrega os valores efetivos dela (sem save pendente)
    const switchEngine = (next: string) => {
        if (debounceRef.current !== null) {
            window.clearTimeout(debounceRef.current);
            debounceRef.current = null;
        }
        engineRef.current = next;
        setEngine(next);
        setSaveState('idle');
        const target = engines?.[next];
        if (target) {
            setValues({...target.params});
            setOverrides({...target.overrides});
        }
    };

    const current = engine !== null ? engines?.[engine] ?? null : null;
    const hasOverrides = Object.keys(overrides).length > 0;

    // Sem dados carregados: nada renderiza (o modal segue sem o painel)
    if (!show || engines === null || !current || current.schema.length === 0) {
        return null;
    }

    return (
        <div className="shrink-0 rounded-xl border border-white/10 bg-gray-900/50">
            {/* Cabeçalho: título + motor + estado do save + colapso */}
            <div className="flex items-center gap-2 px-3 py-2">
                <button
                    type="button"
                    onClick={() => setExpanded((prev) => !prev)}
                    className="flex min-w-0 flex-1 items-center gap-2 text-left"
                >
                    {expanded
                        ? <SlidersVertical size={14} className="shrink-0 text-sky-400"/>
                        : <SlidersHorizontal size={14} className="shrink-0 text-sky-400"/>}
                    <span className="truncate text-xs font-semibold uppercase tracking-wide text-gray-300">
                        {t('title')}
                    </span>
                    {saveState === 'saving' && (
                        <span className="flex shrink-0 items-center gap-1 text-[11px] text-gray-500">
                            <Loader2 size={11} className="animate-spin"/>
                            {t('saving')}
                        </span>
                    )}
                    {saveState === 'saved' && (
                        <span className="shrink-0 text-[11px] text-emerald-400">{t('saved')}</span>
                    )}
                    {saveState === 'error' && (
                        <span className="shrink-0 text-[11px] text-red-400">{t('save_error')}</span>
                    )}
                </button>

                {hasOverrides && (
                    <button
                        type="button"
                        onClick={() => void restoreDefaults()}
                        className="flex shrink-0 items-center gap-1 rounded-md border border-white/10 px-2 py-1 text-[11px] text-gray-400 transition hover:bg-white/5 hover:text-white"
                        title={t('restore')}
                    >
                        <RotateCcw size={11}/>
                        {t('restore')}
                    </button>
                )}

                <select
                    value={engine ?? ''}
                    onChange={(e) => switchEngine(e.target.value)}
                    className="shrink-0 rounded-md border border-white/10 bg-gray-900 px-2 py-1 text-xs text-white focus:border-sky-400 focus:outline-none"
                    title={t('engine_hint')}
                >
                    {Object.entries(engines).map(([id, item]) => (
                        <option key={id} value={id}>{item.label}</option>
                    ))}
                </select>

                <button
                    type="button"
                    onClick={() => setExpanded((prev) => !prev)}
                    className="shrink-0 rounded-md px-1.5 py-1 text-gray-500 transition hover:bg-white/5 hover:text-white"
                    title={expanded ? t('collapse') : t('expand')}
                >
                    {expanded ? '▾' : '▸'}
                </button>
            </div>

            {/* Sliders: um por knob do schema da engine ativa */}
            {expanded && (
                <div className="grid grid-cols-1 gap-x-6 gap-y-2 border-t border-white/10 px-3 py-3 lg:grid-cols-2">
                    {current.schema.map((entry) => {
                        const value = values[entry.key] ?? entry.min;
                        const isOverridden = overrides[entry.key] !== undefined
                            && overrides[entry.key] !== current.defaults[entry.key];
                        const decimals = entry.step < 1 ? 2 : 0;

                        return (
                            <label key={entry.key} className="block" title={t(`params.${entry.key}_help`)}>
                                <span className="mb-1 flex items-baseline justify-between gap-2 text-xs">
                                    <span className={`truncate ${isOverridden ? 'font-semibold text-sky-300' : 'text-gray-400'}`}>
                                        {t(`params.${entry.key}`)}
                                        {isOverridden && <span className="ml-1 text-[10px] text-sky-500">●</span>}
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
                                                if (Number.isFinite(parsed)) updateValue(entry.key, parsed);
                                            }}
                                            className="w-16 rounded border border-white/10 bg-gray-900 px-1.5 py-0.5 text-right text-xs text-white focus:border-sky-400 focus:outline-none"
                                        />
                                        {current.defaults[entry.key] !== undefined
                                            && current.defaults[entry.key] !== value && (
                                            <span className="text-[10px] text-gray-600">
                                                {t('default_value', {value: current.defaults[entry.key]})}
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
                                    onChange={(e) => updateValue(entry.key, Number(e.target.value))}
                                    className="h-1.5 w-full cursor-pointer accent-sky-500"
                                />
                            </label>
                        );
                    })}

                    <p className="col-span-full text-[11px] leading-snug text-gray-600">
                        {t('autosave_hint')}
                    </p>
                </div>
            )}
        </div>
    );
}
