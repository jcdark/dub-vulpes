<?php

namespace App\Providers;

use App\Models\User;
use App\Services\FishAudioApi;
use App\Support\NativeAppKey;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Cliente Fish Audio resolvido pelo container (permite override em testes)
        $this->app->bind(FishAudioApi::class, fn () => FishAudioApi::make());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Desktop com o .env do pacote SEM APP_KEY (cleanup_env_keys): a
        // chave de criptografia é por máquina, gerada na primeira abertura e
        // persistida no appdata — nenhum segredo compartilhado viaja no
        // instalador. O provider NATIVO só roda no request "_native/api/
        // booted"; este hook precisa valer em TODO processo (servidor web e
        // worker da fila leem settings cifradas), por isso mora aqui. O
        // storage já foi remapeado para o appdata pelo vendor (register).
        if (config('nativephp-internal.running') && ! config('app.key')) {
            $key = NativeAppKey::resolve(storage_path('app/app-key.txt'));
            if ($key !== null) {
                config(['app.key' => $key]);
            }
        }

        // O php.ini do Apache (WAMP) e o PHP do EXE podem vir sem CA bundle —
        // aí o Guzzle (HTTP client do Laravel) falha com cURL error 60 em
        // qualquer HTTPS (ex.: validar chave do ElevenLabs). Repassa o mesmo
        // bundle que o Fish Audio já usa (FISH_CA_BUNDLE) para TODAS as
        // chamadas Http:: do app. Closure = config lida na hora da request.
        Http::globalOptions(function () {
            $bundle = (string) config('fish.ca_bundle', '');

            return [
                'verify' => ! (bool) config('fish.verify_ssl', true)
                    ? false
                    : ($bundle !== '' && is_file($bundle) ? $bundle : true),
            ];
        });

        // Admin (role "Admin" do Spatie) passa por TODAS as abilities — é a
        // chave da sessão administrativa (usuários, Log Viewer).
        Gate::before(fn (User $user, string $ability) => $user->hasRole('Admin') ? true : null);

        // O Log Viewer (opcodesio) aborta 403 em produção quando não existe
        // gate DEFINIDO para viewLogViewer — Gate::before sozinho não conta
        // (Gate::has() = false). Este define resolve; non-admin continua
        // barrado pelo Gate normal.
        Gate::define('viewLogViewer', fn (User $user) => $user->hasRole('Admin'));

        // /storage/{path} (disco public, serve=true) precisa responder a
        // Range com 206/Content-Range: o default do framework (StreamedResponse)
        // devolve 200 com o arquivo inteiro e sem Accept-Ranges, e sem isso o
        // <video> do editor não consegue posicionar o meio de um vídeo grande —
        // o seek falha e o playhead da timeline volta para 0 (bug visto com o
        // episódio de 30 MB). BinaryFileResponse trata Range/Accept-Ranges/
        // Last-Modified nativamente (Router::toResponse chama prepare()).
        // Preserva os headers de no-store/CSP do ServeFile e o MIME deduzido
        // pelo adapter (igual ao response() antigo — extensão, não conteúdo).
        Storage::disk('public')->serveUsing(function ($request, $path, $headers) {
            $disk = Storage::disk('public');
            $headers['Content-Type'] ??= $disk->mimeType($path);
            $headers['Content-Length'] ??= $disk->size($path);

            return new BinaryFileResponse(
                $disk->path($path),
                200,
                $headers,
                true,
                'inline',
            );
        });
    }
}
