import { Link, usePage } from '@inertiajs/react';
import {
    AudioLines,
    AudioWaveform,
    Check,
    Clapperboard,
    LogOut,
    Mic,
    Music,
    Settings,
    Smile,
    Speech,
    Tags,
    Users,
} from 'lucide-react';
import { ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

function Tooltip({ label }: { label: string }) {
    return (
        <span className="pointer-events-none absolute left-full top-1/2 z-50 ml-3 hidden -translate-y-1/2 whitespace-nowrap rounded-md bg-black px-2 py-1 text-xs font-medium text-white shadow-lg group-hover:block">
            {label}
        </span>
    );
}

interface SidebarItemProps {
    href: string;
    label: string;
    icon: ReactNode;
    active: boolean;
}

function SidebarItem({ href, label, icon, active }: SidebarItemProps) {
    return (
        <Link
            href={href}
            className={`group relative flex h-12 w-12 items-center justify-center rounded-lg border-l-2 transition-colors ${
                active
                    ? 'border-blue-500 bg-white/10 text-white'
                    : 'border-transparent text-gray-400 hover:bg-white/5 hover:text-white'
            }`}
        >
            <span className="h-6 w-6">{icon}</span>
            <Tooltip label={label} />
        </Link>
    );
}

interface FlyoutOption {
    href: string;
    label: string;
    icon: ReactNode;
    active: boolean;
}

/**
 * Item de GRUPO do menu (lógica TAGs/Vozes): um único botão no rail cujo
 * clique carrega a tela PRINCIPAL (href); o flyout ao lado abre no
 * hover/click e escolhe entre as telas do grupo — a ativa fica marcada.
 * Fecha ao sair com o mouse (com folga para cruzar o vão), ao clicar fora,
 * no Escape e ao navegar.
 */
function SidebarFlyoutItem({
    label,
    icon,
    href,
    options,
    active,
}: {
    label: string;
    icon: ReactNode;
    /** Destino do clique no ícone (a tela principal do grupo). */
    href: string;
    options: FlyoutOption[];
    active: boolean;
}) {
    const { t } = useTranslation();
    const url = usePage().url;
    const [open, setOpen] = useState(false);
    const closeTimer = useRef<number | null>(null);
    const wrapRef = useRef<HTMLDivElement | null>(null);

    const cancelClose = () => {
        if (closeTimer.current !== null) {
            window.clearTimeout(closeTimer.current);
            closeTimer.current = null;
        }
    };

    const scheduleClose = () => {
        cancelClose();
        closeTimer.current = window.setTimeout(() => setOpen(false), 180);
    };

    // Navegou → flyout fecha
    useEffect(() => {
        setOpen(false);
    }, [url]);

    useEffect(() => {
        if (!open) return;

        const onDown = (event: MouseEvent) => {
            if (wrapRef.current && !wrapRef.current.contains(event.target as Node)) {
                setOpen(false);
            }
        };
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setOpen(false);
        };

        document.addEventListener('mousedown', onDown);
        document.addEventListener('keydown', onKey);

        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    useEffect(() => cancelClose, []);

    return (
        <div
            ref={wrapRef}
            className="relative"
            onMouseEnter={() => {
                cancelClose();
                setOpen(true);
            }}
            onMouseLeave={scheduleClose}
        >
            <Link
                href={href}
                className={`group relative flex h-12 w-12 items-center justify-center rounded-lg border-l-2 transition-colors ${
                    active
                        ? 'border-blue-500 bg-white/10 text-white'
                        : 'border-transparent text-gray-400 hover:bg-white/5 hover:text-white'
                }`}
            >
                <span className="h-6 w-6">{icon}</span>
                <Tooltip label={label} />
            </Link>

            {open && (
                <div
                    className="absolute left-full top-1/2 z-50 ml-3 w-52 -translate-y-1/2 rounded-xl border border-white/10 bg-zinc-900 p-2 shadow-2xl"
                    role="menu"
                >
                    <p className="px-2 pb-1.5 pt-0.5 text-[10px] uppercase tracking-wide text-gray-500">
                        {label}
                    </p>
                    {options.map((option) => (
                        <Link
                            key={option.href}
                            href={option.href}
                            className={`flex items-center gap-2.5 rounded-lg px-2 py-2 text-sm transition-colors ${
                                option.active
                                    ? 'bg-white/10 text-white'
                                    : 'text-gray-400 hover:bg-white/5 hover:text-white'
                            }`}
                        >
                            {option.icon}
                            <span className="min-w-0 flex-1 truncate">{option.label}</span>
                            {option.active && <Check size={14} className="shrink-0 text-sky-400" />}
                        </Link>
                    ))}
                </div>
            )}
        </div>
    );
}

function initials(name: string): string {
    return name
        .split(' ')
        .map((part) => part[0])
        .slice(0, 2)
        .join('')
        .toUpperCase();
}

/**
 * Menu lateral (aside) do aplicativo. Compartilhado entre o AppLayout e a
 * tela de edição de capítulos (Editor), que é fullscreen e não usa layout.
 *
 * Grupos de telas afins (TAGs, Vozes) usam o SidebarFlyoutItem: um ícone,
 * o clique abre a principal e o flyout escolhe entre as telas do grupo.
 */
export default function AppSidebar() {
    const { t } = useTranslation();
    const user = usePage().props.auth.user;
    const url = usePage().url;

    return (
        <aside className="sticky top-0 z-40 flex h-screen w-16 shrink-0 flex-col items-center bg-zinc-900 px-3 py-6">
            <nav className="flex flex-col items-center space-y-6">
                <SidebarItem
                    href={route('dashboard')}
                    label="Dub Vulpes"
                    icon={
                        <img
                            src={route('logo-white')}
                            alt="Dub Vulpes"
                            className="h-7 w-7"
                        />
                    }
                    active={url === '/' || url.startsWith('/dashboard')}
                />
                <SidebarItem
                    href={route('projects.index')}
                    label={t('nav.projects')}
                    icon={<Clapperboard className="h-6 w-6" />}
                    active={url.startsWith('/projects')}
                />
                <SidebarItem
                    href={route('songs.index')}
                    label={t('nav.songs')}
                    icon={<Music className="h-6 w-6" />}
                    active={url.startsWith('/songs')}
                />
                <SidebarFlyoutItem
                    label={t('nav.voices')}
                    icon={<Mic className="h-6 w-6" />}
                    href={route('voices.index')}
                    active={url.startsWith('/voices') || url.startsWith('/voice-lab')}
                    options={[
                        {
                            href: route('voices.index'),
                            label: t('nav.voices'),
                            icon: <Mic className="h-4 w-4" />,
                            active: url.startsWith('/voices'),
                        },
                        {
                            href: route('voiceLab.index'),
                            label: t('nav.voice_lab'),
                            icon: <AudioWaveform className="h-4 w-4" />,
                            active: url.startsWith('/voice-lab'),
                        },
                    ]}
                />
                <SidebarItem
                    href={route('tts.index')}
                    label={t('nav.tts')}
                    icon={<Speech className="h-6 w-6" />}
                    active={url.startsWith('/tts')}
                />
                <SidebarFlyoutItem
                    label={t('nav.tags')}
                    icon={<Tags className="h-6 w-6" />}
                    href={route('emotions.index')}
                    active={url.startsWith('/emotions') || url.startsWith('/voice-descriptors')}
                    options={[
                        {
                            href: route('emotions.index'),
                            label: t('nav.emotions'),
                            icon: <Smile className="h-4 w-4" />,
                            active: url.startsWith('/emotions'),
                        },
                        {
                            href: route('voiceDescriptors.index'),
                            label: t('nav.voice_descriptors'),
                            icon: <AudioLines className="h-4 w-4" />,
                            active: url.startsWith('/voice-descriptors'),
                        },
                    ]}
                />
                {Boolean(user.is_admin) && (
                    <SidebarItem
                        href={route('admin.users.index')}
                        label={t('nav.admin_users')}
                        icon={<Users className="h-6 w-6" />}
                        active={url.startsWith('/admin')}
                    />
                )}
            </nav>

            {/* Rodapé */}
            <div className="mt-auto flex flex-col items-center space-y-6">
                <SidebarItem
                    href={route('settings.engines')}
                    label={t('nav.settings')}
                    icon={<Settings className="h-6 w-6" />}
                    active={url.startsWith('/settings')}
                />

                <Link
                    href={route('profile.edit')}
                    className="group relative flex h-12 w-12 items-center justify-center"
                >
                    {user.avatar ? (
                        <img
                            src={user.avatar}
                            alt={user.name}
                            className="h-9 w-9 rounded-full object-cover"
                        />
                    ) : (
                        <span className="flex h-9 w-9 items-center justify-center rounded-full bg-sky-500/20 text-xs font-semibold text-sky-400">
                            {initials(user.name)}
                        </span>
                    )}
                    <Tooltip label={user.name} />
                </Link>

                <Link
                    href={route('logout')}
                    method="post"
                    as="button"
                    className="group relative flex h-12 w-12 items-center justify-center rounded-lg text-gray-400 transition-colors hover:bg-white/5 hover:text-white"
                >
                    <LogOut className="h-6 w-6" />
                    <Tooltip label={t('nav.logout')} />
                </Link>
            </div>
        </aside>
    );
}
