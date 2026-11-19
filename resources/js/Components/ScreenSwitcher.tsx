import { router, usePage } from '@inertiajs/react';
import { AudioLines, AudioWaveform, Mic, Smile, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/** Grupos de telas afins (os mesmos do menu TAGs/Vozes no sidebar). */
type ScreenGroup = 'tags' | 'voices';

/**
 * Alternador compacto das telas de um grupo do menu (TAGs × Vozes): troca
 * de catálogo sem voltar ao menu lateral. Fica no slot `actions` do header
 * (AppLayout) — sempre visível, mesmo estilo do alternador de motor do
 * estúdio de músicas.
 */
export default function ScreenSwitcher({ group }: { group: ScreenGroup }) {
    const { t } = useTranslation();
    const url = usePage().url;

    const options: { href: string; label: string; Icon: LucideIcon }[] =
        group === 'tags'
            ? [
                  { href: route('emotions.index'), label: t('nav.emotions'), Icon: Smile },
                  {
                      href: route('voiceDescriptors.index'),
                      label: t('nav.voice_descriptors'),
                      Icon: AudioLines,
                  },
              ]
            : [
                  { href: route('voices.index'), label: t('nav.voices'), Icon: Mic },
                  { href: route('voiceLab.index'), label: t('nav.voice_lab'), Icon: AudioWaveform },
              ];

    return (
        <div className="inline-flex overflow-hidden rounded-lg border border-white/10">
            {options.map((option) => {
                const active = url.startsWith(option.href);

                return (
                    <button
                        key={option.href}
                        type="button"
                        onClick={() => router.get(option.href)}
                        className={`flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium transition ${
                            active
                                ? 'bg-sky-500 text-gray-950'
                                : 'text-gray-400 hover:text-white'
                        }`}
                    >
                        <option.Icon size={13} />
                        {option.label}
                    </button>
                );
            })}
        </div>
    );
}
