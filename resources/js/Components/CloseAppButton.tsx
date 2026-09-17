import { router, usePage } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/**
 * Fecha o aplicativo desktop (POST /app/quit → Electron encerra o processo).
 * Só existe no app empacotado — no navegador (web/dev) não renderiza nada.
 * `floating` posiciona no canto superior direito da tela (layouts guest,
 * que não têm header).
 */
export default function CloseAppButton({ floating = false }: { floating?: boolean }) {
    const isDesktop = Boolean(usePage().props.isDesktop);
    const { t } = useTranslation();

    if (! isDesktop) {
        return null;
    }

    return (
        <button
            type="button"
            onClick={() => router.post(route('app.quit'))}
            title={t('nav.close_app')}
            aria-label={t('nav.close_app')}
            className={
                floating
                    ? 'fixed right-4 top-4 z-50 flex h-10 w-10 items-center justify-center rounded-lg border border-white/10 bg-gray-900/80 text-gray-400 backdrop-blur transition-colors hover:border-red-500/40 hover:bg-red-500/10 hover:text-red-400'
                    : 'ml-auto flex h-10 w-10 items-center justify-center rounded-lg border border-white/10 text-gray-400 transition-colors hover:border-red-500/40 hover:bg-red-500/10 hover:text-red-400'
            }
        >
            <X size={18} />
        </button>
    );
}
