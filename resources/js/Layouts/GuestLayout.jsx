import ApplicationLogo from '@/Components/ApplicationLogo';
import CloseAppButton from '@/Components/CloseAppButton';
import { Link } from '@inertiajs/react';

export default function GuestLayout({ children }) {
    return (
        <div className="relative flex min-h-screen flex-col items-center bg-gray-950 pt-6 sm:justify-center sm:pt-0">
            {/* Fecha o aplicativo (só existe no desktop empacotado) */}
            <CloseAppButton floating />

            <div>
                <Link href="/">
                    <ApplicationLogo className="h-20 w-20 object-contain" />
                </Link>
            </div>

            <div className="mt-6 w-full overflow-hidden border border-white/10 bg-gray-900 px-6 py-4 shadow-md sm:max-w-md sm:rounded-lg">
                {children}
            </div>
        </div>
    );
}
