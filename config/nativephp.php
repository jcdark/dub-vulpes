<?php

use App\Providers\NativeAppServiceProvider;

return [
    /**
     * The version of your app.
     * It is used to determine if the app needs to be updated.
     * Increment this value every time you release a new version of your app.
     */
    'version' => env('NATIVEPHP_APP_VERSION', '0.1.0'),

    /**
     * The ID of your application. This should be a unique identifier
     * usually in the form of a reverse domain name.
     * For example: com.nativephp.app
     */
    'app_id' => env('NATIVEPHP_APP_ID', 'br.com.dubvulpes.desktop'),

    /**
     * If your application allows deep linking, you can specify the scheme
     * to use here. This is the scheme that will be used to open your
     * application from within other applications.
     * For example: "nativephp"
     *
     * This would allow you to open your application using a URL like:
     * nativephp://some/path
     */
    'deeplink_scheme' => env('NATIVEPHP_DEEPLINK_SCHEME'),

    /**
     * The author of your application.
     */
    'author' => env('NATIVEPHP_APP_AUTHOR', 'fishDub'),

    /**
     * The copyright notice for your application.
     */
    'copyright' => env('NATIVEPHP_APP_COPYRIGHT', '© '.date('Y').' fishDub'),

    /**
     * The description of your application.
     */
    'description' => env('NATIVEPHP_APP_DESCRIPTION', 'Plataforma de dublagem com IA — fishDub'),

    /**
     * The Website of your application.
     */
    'website' => env('NATIVEPHP_APP_WEBSITE', 'https://nativephp.com'),

    /**
     * The default service provider for your application. This provider
     * takes care of bootstrapping your application and configuring
     * any global hotkeys, menus, windows, etc.
     */
    'provider' => NativeAppServiceProvider::class,

    /**
     * A list of environment keys that should be removed from the
     * .env file when the application is bundled for production.
     * You may use wildcards to match multiple keys.
     */
    'cleanup_env_keys' => [
        // APP_KEY nunca vai no pacote: a chave de criptografia é gerada por
        // máquina no primeiro boot (App\Support\NativeAppKey, via
        // AppServiceProvider) — a key do dev não pode ser igual para todos
        // os usuários que baixarem o instalador
        'APP_KEY',
        // Desktop sempre production: sem isso o app empacotado herdaria
        // APP_DEBUG=true do dev e o remapeamento de storage pro appdata
        // (rewriteStoragePath) seria pulado
        'APP_DEBUG',
        'APP_ENV',
        // APP_URL do dev NUNCA pode ir no pacote: URLs geradas em contexto
        // console apontariam pro site de dev (https + cert autoassinado =
        // tela branca no Electron)
        'APP_URL',
        // O token do HF no desktop é por usuário (informado na primeira
        // abertura, vai em storage/app/hf-token.json) — nunca embutir o token
        // da máquina de dev no pacote
        'FISHDUB_HF_TOKEN',
        // Chaves de nuvem também são por usuário (Configurações → Engines,
        // settings cifrados): o fallback global do .env de dev não pode vazar
        // para o instalador
        'FISH_API_KEY',
        'ELEVENLABS_API_KEY',
        // Caminhos de ffmpeg/ffprobe são específicos da máquina de dev (o
        // Apache/fcgid não tem o PATH do usuário); no pacote o binário deve
        // ser resolvido pelo PATH do sistema até a T7 embutir o ffmpeg
        'FISHDUB_FFMPEG',
        'FISHDUB_FFPROBE',
        // Mesmo caso: a venv .venv-fishdub do dev não existe na máquina do
        // usuário (e o pyvenv dela pode apontar para um Python base que não
        // existe mais — "No Python at ..." em todo install de engines). No
        // pacote o interpretante é resolvido pelo PATH/fallback do
        // fishdub.python até a T7 embutir o runtime (resources/python-runtime)
        'FISHDUB_PYTHON',
        // Portas dos sidecars: o .env de dev pode ter overrides (o seedvc
        // de dev rodava em 8767) que colidem com as portas default de OUTRO
        // sidecar no pacote (omnivoice = 8767) — o design do OmniVoice
        // acabava batendo no Seed-VC e tomava 404. No pacote valem os
        // defaults de config/fishdub.php (8765/8766/8767).
        'FISHDUB_RUNNER_URL',
        'FISHDUB_SEEDVC_URL',
        'FISHDUB_OMNIVOICE_URL',
        'AWS_*',
        'AZURE_*',
        'GITHUB_*',
        'DO_SPACES_*',
        '*_SECRET',
        'BIFROST_*',
        'NATIVEPHP_UPDATER_PATH',
        'NATIVEPHP_APPLE_ID',
        'NATIVEPHP_APPLE_ID_PASS',
        'NATIVEPHP_APPLE_TEAM_ID',
        'NATIVEPHP_AZURE_PUBLISHER_NAME',
        'NATIVEPHP_AZURE_ENDPOINT',
        'NATIVEPHP_AZURE_CERTIFICATE_PROFILE_NAME',
        'NATIVEPHP_AZURE_CODE_SIGNING_ACCOUNT_NAME',
    ],

    /**
     * A list of files and folders that should be removed from the
     * final app before it is bundled for production.
     * You may use glob / wildcard patterns here.
     */
    'cleanup_exclude_files' => [
        'build',
        'temp',
        'content',
        'node_modules',
        '*/tests',
        // peso/dados que não faz sentido no bundle (runtime Python é T7;
        // storage/app/public são mídias de PROJETOS do dev — nunca empacotar)
        '.venv-fishdub',
        // Bancos do dev nunca vão no pacote: o banco do usuário nasce LIMPO
        // no appdata e as migrations rodam na primeira abertura — qualquer
        // sqlite embutido aqui seria dado de dev publicado no instalador
        'database/*.sqlite*',
        'engines',
        'storage/app/models',
        'storage/app/tmp',
        'storage/app/env-profile.json',
        'storage/app/public',
        'storage/app/private',
        // token do HF do dev (o do usuário é recriado no appdata em runtime)
        'storage/app/hf-token.json',
        'resources/python/models',
        '.zcode',
        // Ponteiro do Vite dev: se vazar no pacote, o app serve página em
        // branco (scripts apontam pro servidor de dev que não existe lá)
        'public/hot',
    ],

    /**
     * The NativePHP updater configuration.
     */
    'updater' => [
        /**
         * Whether or not the updater is enabled. Please note that the
         * updater will only work when your application is bundled for
         * production.
         *
         * Desligado até existir provedor real de updates: sem isso o
         * Electron lança ENOENT (app-update.yml ausente) em toda abertura.
         */
        'enabled' => env('NATIVEPHP_UPDATER_ENABLED', false),

        /**
         * The updater provider to use.
         * Supported: "github", "s3", "spaces"
         * Note: The "s3" provider is compatible with S3-compatible services like Cloudflare R2.
         */
        'default' => env('NATIVEPHP_UPDATER_PROVIDER', 'spaces'),

        'providers' => [
            'github' => [
                'driver' => 'github',
                'repo' => env('GITHUB_REPO'),
                'owner' => env('GITHUB_OWNER'),
                'token' => env('GITHUB_TOKEN'),
                'vPrefixedTagName' => env('GITHUB_V_PREFIXED_TAG_NAME', true),
                'private' => env('GITHUB_PRIVATE', false),
                'autoupdate_token' => env('GITHUB_AUTOUPDATE_TOKEN'), // Read-only token used by the updater for private repos
                'channel' => env('GITHUB_CHANNEL', 'latest'),
                'releaseType' => env('GITHUB_RELEASE_TYPE', 'draft'),
            ],

            's3' => [
                'driver' => 's3',
                'key' => env('AWS_ACCESS_KEY_ID'),
                'secret' => env('AWS_SECRET_ACCESS_KEY'),
                'region' => env('AWS_DEFAULT_REGION'),
                'bucket' => env('AWS_BUCKET'),
                'endpoint' => env('AWS_ENDPOINT'),
                'path' => env('NATIVEPHP_UPDATER_PATH', null),
                /**
                 * Optional public URL for serving updates (e.g., CDN or custom domain).
                 * When set, updates will be downloaded from this URL instead of the S3 endpoint.
                 * Useful for S3 with CloudFront or Cloudflare R2 with public access
                 * Example: 'https://updates.yourdomain.com'
                 */
                'public_url' => env('AWS_PUBLIC_URL'),
            ],

            'spaces' => [
                'driver' => 'spaces',
                'key' => env('DO_SPACES_KEY_ID'),
                'secret' => env('DO_SPACES_SECRET_ACCESS_KEY'),
                'name' => env('DO_SPACES_NAME'),
                'region' => env('DO_SPACES_REGION'),
                'path' => env('NATIVEPHP_UPDATER_PATH', null),
            ],
        ],
    ],

    /**
     * Queue workers auto-iniciados pelo NativeAppServiceProvider::boot()
     * (request "_native/api/booted", uma única vez por launch).
     *
     * DEIXAR VAZIO DE PROPÓSITO: o vendor (NativeServiceProvider::configureApp)
     * roda fireUpQueueWorkers() em TODO request web quando há entradas aqui —
     * cada request faz um POST síncrono `child-process/start` na API do
     * Electron com timeout de 1 HORA (Client::timeout(60*60)). Se o processo
     * main estiver ocupado no launch (cache de views/rotas, cópia do storage,
     * spawn de processos), o worker único do `artisan serve` trava esperando a
     * resposta e a janela fica branca. Subimos o worker manualmente no boot()
     * do provider — no request booted o main comprovadamente responde.
     */
    'queue_workers' => [],

    /**
     * Define your own scripts to run before and after the build process.
     */
    'prebuild' => [
        // T7 M2/M3: garante ffmpeg/ffprobe e o runtime Python embutidos no
        // pacote (idempotentes — baixam só quando falta algo)
        'php scripts/fetch-media-bin.php',
        'php scripts/fetch-python-runtime.php',
        'npm run build',
    ],

    'postbuild' => [
        // 'rm -rf public/build',
    ],

    /**
     * The NSIS installer configuration for Windows builds.
     *
     * @see https://www.electron.build/generated/nsisoptions
     */
    'nsis' => [
        'delete_app_data_on_uninstall' => env('NATIVEPHP_NSIS_DELETE_APP_DATA', false),
    ],

    /**
     * Custom PHP binary path.
     */
    'binary_path' => env('NATIVEPHP_PHP_BINARY_PATH', null),
];
