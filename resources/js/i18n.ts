import i18next from 'i18next';
import {initReactI18next} from 'react-i18next';

// Um arquivo JSON por categoria (dashboard.json, editor.json...) dentro de
// locales/<idioma> — o nome do arquivo vira o prefixo da chave
// (t('dashboard.title')). Novas categorias não precisam tocar este arquivo.
const modulesByLocale = {
    pt: import.meta.glob('./locales/pt/*.json', {eager: true}),
    en: import.meta.glob('./locales/en/*.json', {eager: true}),
    es: import.meta.glob('./locales/es/*.json', {eager: true}),
    fr: import.meta.glob('./locales/fr/*.json', {eager: true}),
    ch: import.meta.glob('./locales/ch/*.json', {eager: true}),
} as Record<string, Record<string, unknown>>;

const buildResources = (modules: Record<string, unknown>): Record<string, unknown> =>
    Object.entries(modules).reduce<Record<string, unknown>>((acc, [path, module]) => {
        const category = path.split('/').pop()!.replace(/\.json$/, '');
        acc[category] = (module as {default?: unknown}).default ?? module;

        return acc;
    }, {});

// Idiomas da interface (mesma lista da validação de ui_locale no backend).
// 'ch' = chinês (o código i18n do app; a API/locale BCP-47 equivalente é zh).
export const UI_LOCALES = ['pt', 'en', 'es', 'fr', 'ch'] as const;
export type UiLocale = (typeof UI_LOCALES)[number];

/**
 * Campo de um registro catalogado (emoção/descrição de voz) no idioma
 * corrente. Há DUAS convenções de coluna no banco: `emotion_br` (emoções,
 * pt = sufixo _br) e `name_pt` (descritores de voz, pt = sufixo _pt) — por
 * isso o candidato do idioma é seguido de pt e br. Emojis das emoções
 * registradas antes do suporte a es/fr/ch (nome vazio) caem para o
 * português.
 */
export const localeField = <T extends Record<string, unknown>>(
    record: T,
    baseField: string,
    locale: string,
): string => {
    const requested = UI_LOCALES.includes(locale as UiLocale) ? locale : 'pt';
    const candidates = requested === 'pt' ? ['pt', 'br'] : [requested, 'pt', 'br'];

    for (const suffix of candidates) {
        const value = record[`${baseField}_${suffix}`];
        if (typeof value === 'string' && value !== '') return value;
    }

    return '';
};

// Idioma inicial: prop compartilhada `locale` (HandleInertiaRequests) embutida
// no primeiro HTML do Inertia
const initialLocale = (() => {
    try {
        const page = document.getElementById('app')?.getAttribute('data-page');
        const locale = page ? JSON.parse(page)?.props?.locale : null;

        return UI_LOCALES.includes(locale) ? locale : 'pt';
    } catch {
        return 'pt';
    }
})();

void i18next.use(initReactI18next).init({
    // As categorias (dashboard, editor...) ficam ANINHADAS dentro do namespace
    // padrão 'translation' — o segundo nível do resources é o NAMESPACE, não a
    // árvore de chaves: t('dashboard.title') resolve pt → translation → dashboard
    resources: Object.fromEntries(
        Object.entries(modulesByLocale).map(([locale, modules]) => [
            locale,
            {translation: buildResources(modules)},
        ]),
    ),
    lng: initialLocale,
    fallbackLng: 'pt',
    interpolation: {escapeValue: false},
});

export default i18next;
