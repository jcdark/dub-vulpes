import '../css/app.css';
import './bootstrap';
import './i18n';

import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import i18n, { UI_LOCALES } from './i18n';
import { installClientErrorReporting } from './lib/clientErrors';

// Erros do navegador (React/JS) vão para o log do Laravel — visíveis no Log
// Viewer com o prefixo [client]. Instalado antes do primeiro render.
installClientErrorReporting();

const pages = {
    ...import.meta.glob('./Pages/**/*.tsx'),
    ...import.meta.glob('./Pages/**/*.jsx'),
};

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Mantém o idioma do i18n em sincronia com a preferência do usuário (prop
// compartilhada `locale`), inclusive depois de trocar em Configurações
router.on('success', (event) => {
    const locale = event.detail.page.props.locale;
    if (UI_LOCALES.includes(locale) && locale !== i18n.language) {
        i18n.changeLanguage(locale);
    }
});

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => {
        const page =
            pages[`./Pages/${name}.tsx`] ?? pages[`./Pages/${name}.jsx`];

        if (!page) {
            throw new Error(`Página não encontrada: ${name}`);
        }

        return page().then((module) => module.default ?? module);
    },
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);
    },
    progress: {
        color: '#38bdf8',
        delay: 100,
        showSpinner: false,
    },
});
