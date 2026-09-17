import { Link } from '@inertiajs/react';

export default function ResponsiveNavLink({
    active = false,
    className = '',
    children,
    ...props
}) {
    return (
        <Link
            {...props}
            className={`flex w-full items-start border-l-4 py-2 pe-4 ps-3 ${
                active
                    ? 'border-sky-400 bg-sky-500/10 text-sky-400 focus:border-sky-500 focus:bg-sky-500/20 focus:text-sky-300'
                    : 'border-transparent text-gray-400 hover:border-white/30 hover:bg-white/5 hover:text-white focus:border-white/30 focus:bg-white/5 focus:text-white'
            } text-base font-medium transition duration-150 ease-in-out focus:outline-none ${className}`}
        >
            {children}
        </Link>
    );
}
