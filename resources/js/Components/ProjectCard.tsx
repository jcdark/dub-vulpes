import { Link, router } from '@inertiajs/react';
import { Captions, Film, Pencil, Trash2 } from 'lucide-react';
import {
    MouseEvent as ReactMouseEvent,
    useEffect,
    useState,
} from 'react';
import { useTranslation } from 'react-i18next';
import ContextMenu, { ContextMenuItem } from '@/Components/Editor/ContextMenu';

export interface ProjectCardVoice {
    id: number;
    avatar_url: string | null;
}

export interface ProjectCardProject {
    id: number;
    name: string;
    description: string | null;
    cover_path: string | null;
    cover_url?: string | null;
    duration: number; // em segundos
    /** Total de itens da legenda (linhas/blocos de diálogo) do projeto. */
    subtitle_lines?: number;
    voices: ProjectCardVoice[];
}

interface ProjectCardProps {
    project: ProjectCardProject;
    onEdit?: (project: ProjectCardProject) => void;
    onDelete?: (project: ProjectCardProject) => void;
}

function formatDuration(totalSeconds: number): string {
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;

    return [hours, minutes, seconds]
        .map((value) => String(value).padStart(2, '0'))
        .join(':');
}

const MAX_VISIBLE_VOICES = 9;

export default function ProjectCard({ project, onEdit, onDelete }: ProjectCardProps) {
    const { t } = useTranslation();
    const visibleVoices = project.voices.slice(0, MAX_VISIBLE_VOICES);
    const remainingCount = project.voices.length - visibleVoices.length;

    const [menu, setMenu] = useState<{ x: number; y: number } | null>(null);

    const closeMenu = () => setMenu(null);

    // Fecha o menu ao desmontar (evita menu órfão após remoção do card)
    useEffect(() => closeMenu, []);

    const handleContextMenu = (e: ReactMouseEvent<HTMLAnchorElement>) => {
        e.preventDefault();
        setMenu({ x: e.clientX, y: e.clientY });
    };

    const menuItems = (): ContextMenuItem[] => [
        {
            label: t('project_card.view'),
            icon: <Film size={15} />,
            onSelect: () => router.visit(route('projects.show', project.id)),
        },
        {
            label: t('project_card.edit'),
            icon: <Pencil size={15} />,
            onSelect: () => onEdit?.(project),
        },
        {
            label: t('project_card.remove_project'),
            icon: <Trash2 size={15}/>,
            onSelect: () => onDelete?.(project),
        },
    ];

    return (
        <>
            <Link
                href={route('projects.show', project.id)}
                onContextMenu={handleContextMenu}
                style={{ height: 230, flex: '1 1 calc(25% - 12px)', maxWidth: 'calc(25% - 12px)' }}
                className="project-card-item relative flex overflow-hidden rounded-lg border border-white/10 bg-gray-900 shadow-md transition hover:border-sky-500/50"
            >
                {/* Badge: total de itens da legenda (canto superior direito) */}
                <div
                    className="absolute right-2 top-2 z-10 flex items-center gap-1 rounded-full border border-white/10 bg-gray-950/85 px-2.5 py-1 text-[11px] font-semibold text-sky-300 backdrop-blur"
                    title={t('project_card.subtitle_lines')}
                >
                    <Captions size={12} />
                    {project.subtitle_lines ?? 0}
                </div>

                {/* Capa */}
                <div className="w-2/5 shrink-0 self-stretch overflow-hidden bg-gray-800">
                    {project.cover_url || project.cover_path ? (
                        <img
                            src={project.cover_url ?? project.cover_path!}
                            alt={project.name}
                            className="h-full w-full object-cover"
                        />
                    ) : (
                        <div
                            style={{ width: 200 }}
                            className="flex h-full items-center justify-center text-gray-600"
                        >
                            <Film size={40} />
                        </div>
                    )}
                </div>

                {/* Conteúdo */}
                <div className="flex h-full w-3/5 min-w-0 flex-col overflow-hidden p-4">
                    <h3 className="truncate text-base font-bold text-white">
                        {project.name}
                    </h3>

                    <p className="mt-1 text-xs text-gray-400">
                        {t('project_card.duration', {duration: formatDuration(project.duration)})}
                    </p>

                    <p className="mt-2 line-clamp-2 text-sm text-gray-300">
                        {project.description || t('project_card.no_description')}
                    </p>

                    {/* Vozes usadas */}
                    <div className="mt-3 flex items-center gap-2">
                        <span className="shrink-0 text-xs text-gray-400">
                            {t('project_card.voices_used')}
                        </span>
                        {project.voices.length > 0 ? (
                            <div className="flex items-center -space-x-2 overflow-hidden">
                                {visibleVoices.map((voice) => (
                                    <img
                                        key={voice.id}
                                        src={voice.avatar_url ?? undefined}
                                        alt=""
                                        className="h-7 w-7 shrink-0 rounded-full border-2 border-gray-900 bg-gray-700 object-cover"
                                    />
                                ))}
                                {remainingCount > 0 && (
                                    <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 border-gray-900 bg-gray-700 text-[10px] font-semibold text-gray-300">
                                        {MAX_VISIBLE_VOICES}+
                                    </span>
                                )}
                            </div>
                        ) : (
                            <span className="text-xs text-gray-500">
                                {t('project_card.none')}
                            </span>
                        )}
                    </div>

                    <div className="mt-auto flex justify-end pt-3">
                        <span className="rounded-md bg-red-600 px-4 py-1.5 text-sm font-medium text-white transition hover:bg-red-700">
                            {t('project_card.view_project')}
                        </span>
                    </div>
                </div>
            </Link>

            {menu && (
                <ContextMenu
                    x={menu.x}
                    y={menu.y}
                    items={menuItems()}
                    onClose={closeMenu}
                />
            )}
        </>
    );
}
