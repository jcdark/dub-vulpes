<?php

namespace App\Http\Middleware;

use App\Services\SettingsRepository;
use App\Support\HfToken;
use App\Support\InstallerLocale;
use App\Support\SettingKeys;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // loadMissing('roles'): a sidebar/rotas admin precisam saber se o
            // usuário tem o Profile "Admin" sem carregar a relação em todo lugar
            'auth' => [
                'user' => $request->user()?->loadMissing('roles'),
            ],
            // Flash de status (back()->with('status', ...)): sem isto a
            // mensagem nunca chega às props do Inertia e a UI fica muda
            'status' => fn () => $request->session()->get('status'),
            // Marca e versão do app (header da tela inicial; a versão vem do
            // NativePHP — no desktop é a NATIVEPHP_APP_VERSION do build)
            'app' => [
                'name' => 'Dub Vulpes',
                'version' => (string) config('nativephp.version'),
            ],
            // Contexto desktop (app empacotado): o CloseAppButton só existe lá
            'isDesktop' => (bool) config('nativephp-internal.running'),
            // Token do Hugging Face presente (env da máquina ou informado no
            // desktop)? O Dashboard usa para exibir o modal de configuração
            'hfTokenSet' => fn () => HfToken::isSet(),
            // Idioma da interface (pt/en/es/fr/ch): preferência do usuário e,
            // sem preferência, o idioma escolhido no instalador (desktop) —
            // usado pelo i18n
            'locale' => fn () => $request->user() !== null
                ? (app(SettingsRepository::class)->get($request->user(), SettingKeys::UI_LOCALE) ?? InstallerLocale::resolve())
                : InstallerLocale::resolve(),
        ];
    }
}
