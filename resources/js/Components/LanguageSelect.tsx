import {useTranslation} from 'react-i18next';

/** Opções de idioma (valor BCP-47 + bandeira flagcdn), PT-BR e PT-PT inclusos. */
export const LANGUAGE_OPTIONS: {value: string; flag: string}[] = [
    {value: 'pt-BR', flag: 'br'},
    {value: 'pt-PT', flag: 'pt'},
    {value: 'en-US', flag: 'us'},
    {value: 'en-GB', flag: 'gb'},
    {value: 'es-ES', flag: 'es'},
    {value: 'fr-FR', flag: 'fr'},
    {value: 'de-DE', flag: 'de'},
    {value: 'it-IT', flag: 'it'},
    {value: 'ja-JP', flag: 'jp'},
    {value: 'ko-KR', flag: 'kr'},
    {value: 'zh-CN', flag: 'cn'},
    {value: 'ru-RU', flag: 'ru'},
];

/**
 * Bandeira (código flagcdn, minúsculo) de um idioma BCP-47. A região vence:
 * pt-BR→br, pt-PT→pt, en-GB→gb; sem região usa o mapa base (en→us, ja→jp…).
 */
export function flagCountry(language: string): string | null {
    const normalized = language.trim().replace('_', '-');
    if (normalized === '') return null;

    const [lang, region] = normalized.split('-');
    if (region && /^[a-zA-Z]{2}$/.test(region)) {
        return region.toLowerCase();
    }
    if (!/^[a-z]{2}$/i.test(lang)) {
        return null;
    }

    // Sem região: mapa base para o país majoritário do idioma
    const base: Record<string, string> = {en: 'us', ja: 'jp', zh: 'cn', ko: 'kr', pt: 'br'};

    return base[lang.toLowerCase()] ?? lang.toLowerCase();
}

/** Nome do idioma localizado (Intl.DisplayNames com fallback no código). */
export function languageLabel(value: string, locale: string): string {
    try {
        return new Intl.DisplayNames([locale || 'pt-BR'], {type: 'language'}).of(value) ?? value;
    } catch {
        return value;
    }
}

interface LanguageSelectProps {
    id?: string;
    value: string;
    onChange: (value: string) => void;
    /** Rótulo da opção vazia; omite a opção vazia quando não informado. */
    emptyLabel?: string;
    className?: string;
}

/** Select de idioma com a bandeira da seleção atual ao lado do campo. */
export default function LanguageSelect({id, value, onChange, emptyLabel, className}: LanguageSelectProps) {
    const {i18n} = useTranslation();
    const flag = value !== '' ? flagCountry(value) : null;
    // Valor salvo fora do catálogo (ex.: "pt" vindo do Fish) entra como opção
    // extra para o select não "pular" para outro idioma visualmente
    const extraOption = value !== '' && !LANGUAGE_OPTIONS.some((option) => option.value === value)
        ? [{value, flag: flag ?? 'br'}]
        : [];
    const options = [...LANGUAGE_OPTIONS, ...extraOption];

    return (
        <div className={`relative ${className ?? ''}`}>
            {flag && (
                <img
                    src={`https://flagcdn.com/w20/${flag}.png`}
                    alt={flag}
                    width={18}
                    height={13}
                    className="pointer-events-none absolute left-3 top-1/2 z-10 -translate-y-1/2 rounded-[2px] object-contain"
                />
            )}
            <select
                id={id}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className={`w-full appearance-none rounded-md border border-white/10 bg-gray-900 py-2 pr-8 text-sm text-white shadow-sm focus:border-sky-400 focus:outline-none ${flag ? 'pl-9' : 'pl-3'}`}
            >
                {emptyLabel !== undefined && <option value="">{emptyLabel}</option>}
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {languageLabel(option.value, i18n.language)}
                    </option>
                ))}
            </select>
            <span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-[10px] text-gray-500">
                ▾
            </span>
        </div>
    );
}
