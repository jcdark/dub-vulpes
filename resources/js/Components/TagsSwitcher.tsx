import { router, usePage } from '@inertiajs/react';
import { AudioLines, Smile } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/**
 * Alternador compacto das duas telas do menu TAGs (Emoções × Descrição de
 * Voz): permite trocar de catálogo sem voltar ao menu lateral. Mesmo estilo
 * do alternador de motor do estúdio de músicas.
 */
export default function TagsSwitcher() {
    const { t } = useTranslation();
    const url = usePage().url;

    const options = [
        {
            href: route('emotions.index'),
            label: t('nav.emotions'),
            Icon: Smile,
            active: url.startsWith('/emotions'),
        },
        {
            href: route('voiceDescriptors.index'),
            label: t('nav.voice_descriptors'),
            Icon: AudioLines,
            active: url.startsWith('/voice-descriptors'),
        },
    ];

    return (
        <div className="inline-flex overflow-hidden rounded-lg border border-white/10">
            {options.map((option) => {
                const { Icon } = option;

                return (
                    <button
                        key={option.href}
                        type="button"
                        onClick={() => router.get(option.href)}
                        className={`flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium transition ${
                            option.active
                                ? 'bg-sky-500 text-gray-950'
                                : 'text-gray-400 hover:text-white'
                        }`}
                    >
                        <Icon size={13} />
                        {option.label}
                    </button>
                );
            })}
        </div>
    );
}
