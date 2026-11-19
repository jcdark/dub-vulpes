import { Link, usePage } from '@inertiajs/react';
import {
    AudioLines,
    AudioWaveform,
    Clapperboard,
    Home,
    LogOut,
    Mic,
    Music,
    Settings,
    Smile,
    Speech,
    Users,
} from 'lucide-react';
import { ReactNode } from 'react';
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
                <SidebarItem
                    href={route('voices.index')}
                    label={t('nav.voices')}
                    icon={<Mic className="h-6 w-6" />}
                    active={url.startsWith('/voices')}
                />
                <SidebarItem
                    href={route('tts.index')}
                    label={t('nav.tts')}
                    icon={<Speech className="h-6 w-6" />}
                    active={url.startsWith('/tts')}
                />
                <SidebarItem
                    href={route('voiceLab.index')}
                    label={t('nav.voice_lab')}
                    icon={<AudioWaveform className="h-6 w-6" />}
                    active={url.startsWith('/voice-lab')}
                />
                <SidebarItem
                    href={route('emotions.index')}
                    label={t('nav.emotions')}
                    icon={<Smile className="h-6 w-6" />}
                    active={url.startsWith('/emotions')}
                />
                <SidebarItem
                    href={route('voiceDescriptors.index')}
                    label={t('nav.voice_descriptors')}
                    icon={<AudioLines className="h-6 w-6" />}
                    active={url.startsWith('/voice-descriptors')}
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
