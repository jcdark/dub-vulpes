import {ChevronDown, Search} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';

export interface AvatarSelectOption {
    value: string | number;
    label: string;
    avatarUrl?: string | null;
    hint?: string | null;
}

interface AvatarSelectProps {
    id?: string;
    value: string | number;
    options: AvatarSelectOption[];
    onChange: (value: string | number) => void;
    /** Inclui a opção vazia (value '') com o rótulo informado. */
    emptyLabel?: string;
    disabled?: boolean;
}

/** Normaliza para busca: sem acentos e minúsculas — "Maria Tavares" ≈ "maria tavares". */
const normalize = (value: string) =>
    value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

/** Opção do seletor: avatar (foto ou inicial) + nome (+ dica). */
function OptionRow({option, emptyLabel}: {option: AvatarSelectOption; emptyLabel?: string}) {
    const isEmpty = option.value === '';

    return (
        <>
            {option.avatarUrl ? (
                <img src={option.avatarUrl} alt="" className="h-8 w-8 shrink-0 rounded-full object-cover"/>
            ) : (
                <span
                    className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${
                        isEmpty ? 'bg-gray-700 text-gray-400' : 'bg-sky-500/20 text-sky-400'
                    }`}
                >
                    {isEmpty ? '—' : option.label.slice(0, 1).toUpperCase()}
                </span>
            )}
            <span className="min-w-0 flex-1 text-left">
                <span className="block truncate text-sm text-gray-200">
                    {isEmpty ? (emptyLabel ?? option.label) : option.label}
                </span>
                {option.hint && (
                    <span className="block truncate text-[11px] text-gray-500">{option.hint}</span>
                )}
            </span>
        </>
    );
}

/**
 * Select com avatar: lista de opções com foto/inicial ao lado do nome —
 * usado para voz que fala o texto e voz de referência na tela TTS. Regra do
 * projeto: todo seletor de voz tem campo de busca no topo do dropdown
 * filtrando pelo nome digitado (sem acento/caixa alta).
 */
export default function AvatarSelect({id, value, options, onChange, emptyLabel, disabled}: AvatarSelectProps) {
    const {t} = useTranslation('translation', {keyPrefix: 'tts'});
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const rootRef = useRef<HTMLDivElement>(null);
    const searchRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (!open) return;
        const close = (event: MouseEvent) => {
            if (!rootRef.current?.contains(event.target as Node)) setOpen(false);
        };
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setOpen(false);
        };
        window.addEventListener('click', close);
        window.addEventListener('keydown', onKey);
        searchRef.current?.focus();
        return () => {
            window.removeEventListener('click', close);
            window.removeEventListener('keydown', onKey);
        };
    }, [open]);

    // Filtro por semelhança no nome (ou dica): normaliza antes de comparar
    const needle = normalize(query);
    const matches = (option: AvatarSelectOption) =>
        needle === ''
        || normalize(option.label).includes(needle)
        || (option.hint ? normalize(option.hint).includes(needle) : false);

    const withEmpty = emptyLabel !== undefined
        ? [{value: '', label: emptyLabel, avatarUrl: null, hint: null}, ...options]
        : options;
    const visible = withEmpty.filter((option) => option.value === '' || matches(option));
    const current = withEmpty.find((option) => option.value === value) ?? withEmpty[0];

    return (
        <div ref={rootRef} className="relative">
            <button
                type="button"
                id={id}
                onClick={() => {
                    setOpen((state) => {
                        if (!state) setQuery('');
                        return !state;
                    });
                }}
                disabled={disabled}
                className="flex w-full items-center gap-2 rounded-md border border-gray-700 bg-gray-900 px-2.5 py-1.5 text-sm text-white transition hover:border-sky-500/60 focus:border-sky-500 focus:outline-none disabled:cursor-not-allowed disabled:opacity-50"
            >
                {current && <OptionRow option={current} emptyLabel={emptyLabel}/>}
                <ChevronDown size={14} className="shrink-0 text-gray-500"/>
            </button>

            {open && (
                <div className="absolute z-30 mt-1 w-full overflow-hidden rounded-md border border-white/10 bg-gray-900 shadow-2xl">
                    <div className="relative border-b border-white/10 p-1.5">
                        <Search size={13} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500"/>
                        <input
                            ref={searchRef}
                            type="text"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('voice_search_placeholder')}
                            autoComplete="off"
                            className="w-full rounded-md border border-white/10 bg-gray-950 py-1.5 pl-8 pr-2.5 text-sm text-white placeholder-gray-600 focus:border-sky-400 focus:outline-none"
                        />
                    </div>
                    <div className="max-h-64 overflow-y-auto py-1">
                        {visible.length === 0 ? (
                            <p className="px-3 py-3 text-center text-xs text-gray-500">
                                {t('voice_search_no_results')}
                            </p>
                        ) : (
                            visible.map((option) => (
                                <button
                                    key={String(option.value)}
                                    type="button"
                                    onClick={() => {
                                        onChange(option.value);
                                        setOpen(false);
                                    }}
                                    className={`flex w-full items-center gap-2 px-2.5 py-1.5 transition ${
                                        option.value === value
                                            ? 'bg-sky-500/15'
                                            : 'hover:bg-white/5'
                                    }`}
                                >
                                    <OptionRow option={option} emptyLabel={emptyLabel}/>
                                    {option.value === value && (
                                        <span className="shrink-0 text-[10px] font-semibold text-sky-400">✓</span>
                                    )}
                                </button>
                            ))
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
