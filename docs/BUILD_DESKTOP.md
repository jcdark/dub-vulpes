# Build do executável desktop (NativePHP) — fishDub

Estado após a T6: o projeto está integrado ao **NativePHP desktop v2.2**
(Laravel 13, PHP 8.3+, Node 22+, Electron). O `native:build win` gera o
instalador NSIS com o app completo — a infraestrutura de Python local
(runtime + modelos) é o escopo da T7.

## Pré-requisitos

- PHP ≥ 8.3 (CLI), Composer 2, **Node 22+**, npm
- Windows 10+ para build Windows (`win`)
- `ffmpeg`/`ffprobe` continuam pré-requisito de sistema (a T7 avaliará o
  empacotamento)

## Comandos

```bash
composer install
npm install

# dev (janela Electron com hot reload do app Laravel):
composer native:dev

# build do instalador Windows (dist/):
php artisan native:build win
```

O `prebuild` já roda `npm run build` automaticamente.

## O que o instalador inclui

- O app Laravel completo (Inertia/React) rodando em runtime PHP embutido
- **SQLite automático** em `{appdata}/br.com.fishdub.desktop/database/`
  (config `app_id`) — em produção desktop use `DB_CONNECTION=sqlite`,
  `SESSION/QUEUE/CACHE=database` no `.env` de build
- **Queue worker nativo** (config `nativephp.queue_workers`) com timeout
  3600 e 512 MB — roda os jobs de transcrição/geração sem terminal aberto
- **ai-runner (Chatterbox)**: se existir `resources/python-runtime/` com o
  Python dedicado (convenção da T7), o `NativeAppServiceProvider` sobe o
  sidecar automaticamente via `ChildProcess` e marca
  `fishdub.runner_available`; sem o runtime, o app abre normalmente e as
  engines de nuvem (Fish Audio/ElevenLabs) funcionam — os motores locais
  aparecem como "runner inativo" nas Configurações → Engines

## Checklist de build (T6)

1. `.env` de build: `APP_NAME=fishDub` (define o nome do instalador!), 
   `APP_ENV=production`, `DB_CONNECTION=sqlite`,
   `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`,
   `CACHE_STORE=database`, `APP_DEBUG=false`
2. `php artisan native:build win`
3. Instalar o `.exe` gerado em `nativephp/electron/dist/` numa **máquina
   limpa** (sem PHP/Node)
4. Smoke: registrar conta → criar projeto → capítulo com vídeo → importar
   SRT → gerar áudio com voz do Fish → mixdown → download FLAC
5. Versionar: subir `NATIVEPHP_APP_VERSION` a cada release (migrations rodam
   na máquina do usuário quando a versão muda)

## Aprendizados do primeiro build (04/09/2026)

- **Branding**: o nome do instalador vem de `APP_NAME` (env
  `NATIVEPHP_APP_NAME` → `productName` do electron-builder), não do
  package.json do electron.
- **winCodeSign / symlinks**: o 7-Zip do electron-builder falha (exit 2) ao
  extrair o cache de assinatura porque os symlinks do macOS exigem
  privilégio. Workaround: extrair manualmente uma vez, com o nome final que
  o builder espera, ignorando o erro (os symlinks darwin não são usados no
  build Windows):
  `7za x -y "%LOCALAPPDATA%\electron-builder\Cache\winCodeSign\winCodeSign-2.6.0" <o .7z baixado>`
  (as ferramentas necessárias — `rcedit-x64.exe`, `windows-10/` — extraem
  normalmente).
- **Nunca empacotar dados de dev**: `cleanup_exclude_files` inclui
  `storage/app/public` e `storage/app/private` — o primeiro build saiu com
  771 MB por causa das mídias dos projetos de dev; com as exclusões corretas
  o instalador ficou em **118 MB**.
- **Bug nativephp 2.2.1**: `FreshCommand`/`WipeDatabaseCommand` definem só
  `$name` e herdam o `$signature` do pai, quebrando `artisan list`/`tinker`
  ("registered under multiple names"). Corrigido por
  `scripts/patch-nativephp-commands.php` (rodando no `post-autoload-dump`).
- **`composer runner`**: o Composer mata scripts em 300 s — o script já usa
  `Composer\Config::disableProcessTimeout` (ou rode `php artisan
  fish:runner` direto).

## Primeira instalação de teste — comportamento observado (09/09/2026)

Loop completo validado na máquina de dev (build → install → first run → uso):

1. **`native:run` (dev)**: janela Electron abre, login 200 na porta **8100**, SQLite
   dev (`database/nativephp.sqlite`) criado e migrado sozinho — zero contato com o
   PostgreSQL do dev. Se `public/hot` existir sem `npm run dev` rodando, a janela
   abre sem CSS/JS: mova o `hot` para cair nos assets compilados.
2. **`native:build win`** pede a arquitetura interativamente se não vier no
   argumento — **sempre passe `x64`** (`php artisan native:build win x64`),
   especialmente em background/CI.
3. Instalador one-click (118 MB): instala em `%LOCALAPPDATA%\Programs\fishdub`
   **sem pedir admin**; desinstalador incluso.
4. Primeira abertura (log do app):
   `Storage path: %APPDATA%\fishDub\storage` → `Caching view and routes...` →
   `Migrating database...` → `PHP Server started on port: 8100` →
   **`Process [queue_default] spawned!`** — storage, migrations, servidor e worker
   de fila sobem sozinhos. (Observado: o appdata usado foi `Roaming/fishDub`,
   derivado do nome do app, e não do `app_id`.)
5. **Registro testado por HTTP** no app instalado: POST `/register` → 302; conta
   criada no SQLite do app (`Roaming/fishDub/database/database.sqlite`, WAL) e o
   PostgreSQL do dev seguiu intocado — isolamento confirmado. Usuário de teste
   removido em seguida (app limpo para o primeiro cadastro real).
6. Ícone do app gerado em `resources/nativephp/icon.png` (1024×1024, barras de voz
   sky→emerald sobre `#0B1220`) — via GD, ver conceito "Multivox A" em
   `docs/branding/`.

Pendente de validação (próximos testes): gerar voz Fish → mixdown no app instalado
(exige FFmpeg no PATH), fechar o app e conferir que php/queue-worker não ficam
órfãos, bump de versão rodando migrations.

### Ajuste desta build

`cleanup_env_keys` passou a incluir `APP_DEBUG`/`APP_ENV`: sem isso o pacote herdava
`APP_DEBUG=true` do dev e o **remapeamento de storage pro AppData era pulado**
(`rewriteStoragePath` só roda fora de debug) — o app gravaria na pasta de instalação.

### Tela branca persistente — causa raiz (builds de 23h+)

O `APP_URL` do dev (`https://deve.fishdub.com.br`, certificado autoassinado)
vazava no pacote e a janela podia carregá-lo — o Electron recusa cert
autoassinado sem aviso e abre **tela branca**. Correções (todas permanentes):

1. `APP_URL` entrou no `cleanup_env_keys` (o pacote não carrega o domínio do dev);
2. `NativeAppServiceProvider` fixa a URL da janela no servidor interno:
   `Window::open()->url(request()->getSchemeAndHttpHost().'/')` — imune a
   qualquer APP_URL;
3. auto-updater desligado por padrão (`NATIVEPHP_UPDATER_ENABLED` default false)
   — sem servidor de updates o Electron lança ENOENT (app-update.yml) em toda
   abertura.

Verificação sem abrir o app: `/login` responde 200 com `build/assets/*` em
`http://127.0.0.1:8100`, o Ziggy da página aponta `127.0.0.1:8100` e o log
registra redirect "Unauthenticated" (a janela pediu rota autenticada sem sessão).

### Tela branca — causa raiz real (build de 10/09/2026, manhã)

O fix do APP_URL não bastou: a janela continuava branca **sem nenhuma trilha no
log**. Reproduzindo com o app instalado e sondando o servidor interno, tudo
morria junto: porta 8100 (PHP) **e** porta 4000 (API do Electron) deixavam de
responder. O log do dia mostrou o fio da meada:

```
production.ERROR: Maximum execution time of 30 seconds exceeded   # stack vazio = syscall bloqueada
production.ERROR: Target class [translator] does not exist        # erro renderizando o erro: request morreu ANTES de terminar o boot dos providers
```

Cadeia completa:

1. O `NativeServiceProvider` do vendor (`configureApp()`) roda em **todo
   request web** em contexto nativo e chama `fireUpQueueWorkers()` quando há
   entradas em `nativephp.queue_workers` → `ChildProcess::artisan()` → **POST
   síncrono `child-process/start` na API do Electron (porta 4000)**;
2. o cliente HTTP do vendor espera **1 hora** por resposta
   (`Client::timeout(60 * 60)`, `vendor/nativephp/desktop/src/Client/Client.php`);
3. o servidor PHP interno é **single-worker** (`artisan serve` sem
   `--workers`) — um request preso na espera = **todos** os outros na fila;
4. no launch o main do Electron está ocupado (cópia do storage, "Caching view
   and routes...", spawn de processos; no meu teste, stdout morto do shell que
   lançou o exe) → o POST não é respondido → o worker trava → a janela (que só
   aparece no `did-finish-load`) fica **branca para sempre**.

Correção (10/09/2026): `nativephp.queue_workers => []` no config e o worker é
subido **no `NativeAppServiceProvider::boot()`** — que só roda no request
`_native/api/booted` (o controller do vendor o invoca), momento em que o main
comprovadamente responde (foi ele que fez o request). Com isso, nenhum request
comum do app faz chamada bloqueante à API do Electron. A rota inicial também
mudou: `'/'` É o dashboard (`DashboardController` + middleware `auth,verified`,
nome `dashboard`) e `/dashboard` vira redirect — a janela abre direto na home.

Sinais de saúde pós-fix: janela renderiza, `/login` responde 200 por curl
repetido durante minutos, porta 4000 responde, e o processo `queue_default`
aparece como filho do exe (Gerenciador de Tarefas).

### Tela branca APÓS o login — bug do frontend em conta sem projetos (10/09/2026)

Com o servidor são, a tela de login renderizava mas o dashboard abria em
branco. Reproduzindo no navegador contra `127.0.0.1:8100` (o app atende
requests externos; o middleware do vendor `PreventRegularBrowserAccess`
não está ativo no pacote): login OK → `'/'` com `#app` **vazio** — React
não montou nada. Causa: `Dashboard.tsx` computava
`route('projects.show', { project: lastProject?.id })` com `lastProject`
null (conta recém-criada, sem projetos) → Ziggy lança "Missing required
parameter" no primeiro render → árvore inteira desmontada. No site de dev
nunca apareceu porque a conta do dono tem projetos.

Correção + telemetria:

1. `projectHref` agora guarda o null (`'#'`) — `resources/js/Pages/Dashboard.tsx`;
2. erros não tratados do navegador (window.onerror + unhandledrejection) vão
   para `POST /client-errors` → `Log::error('[client] ...')` — visíveis no
   **Log Viewer** (`/log-viewer`, `opcodesio/log-viewer`, só Admin). É o
   mecanismo para diagnosticar "tela branca" sem DevTools no desktop.



## Instalador assistido completo (15/09/2026)

Assistente NSIS em 4 passos, na ordem: **1)** escolha do idioma
(pt-BR/en/es/fr/zh-CN) → **2)** Termo de Uso + Política de Privacidade
(documentos combinados, um aceite) → **3)** GNU GPL-3.0 (pt-BR = tradução não
oficial do gnu.org; o texto legal é o inglês) → **4)** escolha da pasta de
instalação. Antes de qualquer janela do app, uma **splash flutuante** sem
moldura (640×360, fundo `#26282e`, `logo-horizontal.png` centralizada) cobre o
boot do PHP e fecha quando a janela principal carrega.

- `oneClick: false`, `allowToChangeInstallationDirectory: true`,
  `installerLanguages` (códigos com underscore — `ptBR` quebra o NSIS com
  "Language name is unknown") e `multiLanguageInstaller: true` em
  `nativephp/electron/electron-builder.mjs`.
- As **duas páginas de aceite** e a gravação do idioma ficam em
  `nativephp/electron/build/installer.nsh` (`nsis.include`): o macro
  `licensePage` substitui a página de licença padrão do electron-builder (por
  isso NÃO deve existir `nsis.license` nem `build/license_*.txt` — a presença
  deles faz o builder gerar o macro dele e colidir com o nosso).
- **Assets do instalador** (ícones, header 150×57 e sidebars 164×314 com a logo, textos dos
  termos e GPLs) são gerados por `scripts/build-installer-assets.py` a partir
  de `public/images/` (`icone-app.png`, `logo.png`, `logo-horizontal.png`) e
  `docs/` (TERMO_DE_USO.md + POLITICA_DE_PRIVACIDADE.md). Rodar
  `.venv-fishdub/Scripts/python.exe scripts/build-installer-assets.py` sempre
  que a marca ou os docs legais mudarem.
- **Idioma escolhido → config do app**: o `customInstall` do installer.nsh
  grava o LangId em `resources/build/installer-language.txt`; no app
  empacotado isso é `dirname(base_path())`. `App\Support\InstallerLocale`
  resolve o locale (fallback `pt`) e `HandleInertiaRequests` o usa enquanto o
  usuário não salva preferência própria (Configurações). Trocar o idioma no
  app depois NÃO regrava o arquivo do instalador.
- **Splash**: `nativephp/electron/src/main/index.js` cria a janela antes do
  `NativePHP.bootstrap` e a fecha na primeira `did-finish-load` de outra
  janela (+500 ms), com teto de 45 s. O logo vem de
  `src/main/splash-logo.js` (data URL gerada pelo script de assets).
- **App aberto/órfãos travam a instalação** (visto em 15/09 à noite): o
  `CHECK_APP_RUNNING` do electron-builder mata processos sob `$INSTDIR` (via
  PowerShell/CIM) e, se falhar 2× (processo **elevado** — filho de uma
  execução do app como admin — ou travado), entra em loop no diálogo "feche
  a janela". A extração também pode travar em arquivo em uso SEM diálogo
  (barra parada no meio do "Installing"). Correção: `build/kill-app.ps1`
  (chamado pelo `customInit` do `installer.nsh`) mata `dub-volpes.exe`,
  `fishdub.exe` e `php.exe` sob `$INSTDIR`/`$LegacyDir` ou sem caminho
  resolvível no contexto comum e, só se sobrar algo, pede **UM UAC** para
  repetir a limpeza como admin. Recusar o UAC não trava (cai no diálogo
  padrão). Na máquina de dev ficou um `php.exe` zumbi elevado e sem caminho
  ("Acesso negado" até para taskkill) — só morre com reboot.
- **Legado fishDub 0.1.0 envenena o instalador novo** (mesmo GUID
  `330fd481...` do `app_id`): o `InstallLocation` antigo (`...\Programs\fishdub`)
  vira o default da pasta (o usuário via "FishDub" no destino) e o
  `uninstallOldVersion` **ExecWaita o desinstalador velho**, que trava no
  php elevado órfão — por isso o hang ocorria MESMO mudando o diretório (o
  passo vem do registro, não da pasta escolhida). Correção no `customInit`:
  se o `InstallLocation` gravado não contém `dub-vulpes` (`APP_FILENAME`
  atual), limpa `InstallLocation`/`ShortcutName`/`KeepShortcuts` + a chave de
  uninstall antiga e reseta `$INSTDIR` para `...\Programs\dub-vulpes`; o
  `kill-app.ps1` também mata `fishdub.exe` e php sob a pasta velha, apaga
  `Programs\fishdub` e os atalhos `fishDub.lnk`. Em máquina limpa ou upgrade
  0.2.0→0.2.1 o guard não dispara (o InstallLocation contém `dub-vulpes`).
- **Reinstalação por cima do app ABERTO = freeze em ~40%** (forense de
  15/09, noite): o payload tem 455 MB em 7.794 arquivos e o `dub-volpes.exe`
  de 209 MB sozinho ocupa **28%→74% da barra** — barra parada em ~40% =
  escrevendo esse exe. O fluxo extrai para temp e copia por cima; com o app
  aberto a cópia falha EM SILÊNCIO e o fallback de extração direta pendura
  no arquivo em uso. Correção: o macro **`customCheckAppRunning`**
  (installer.nsh) substitui o check padrão — roda o `kill-app.ps1` **já com
  o `$INSTDIR` final** (depois da página de diretório) e só então chama o
  check original (`_CHECK_APP_RUNNING`) como rede de segurança. Detalhe de
  compilação: definindo `customCheckAppRunning`, o template PULA
  `!include getProcessInfo.nsh` e `Var pid`
  (allowOnlyOneInstallerInstance.nsh:5-8) — o `customHeader` do
  installer.nsh os declara (top-level: o arquivo define Functions, proibido
  dentro de Function/Section). O instalador atual **não emite log nenhum**
  (exigiria makensis customizado com `customNsisBinary.debugLogging`) —
  fora de escopo.
- **Identidade nova de aplicativo (0.2.1)**: `NATIVEPHP_APP_ID` mudou de
  `br.com.fishdub.desktop` para `br.com.dubvulpes.desktop` — GUID do NSIS
  novo (`3a69b35c-...`), instalador nasce SEM qualquer herança das
  instalações antigas (sem `uninstallOldVersion` de versões do GUID velho,
  sem pasta/registro herdados). Verificado no vendor: o `app_id` NÃO afeta
  banco SQLite/storage/appdata (esses derivam do nome do app,
  `%APPDATA%\dub-vulpes`) — só identidade de instalador/taskbar. Máquinas
  com a instalação antiga: desinstalar manualmente uma vez (Configurações →
  Apps). Alternativa à prova de falhas para testadores: **ZIP portátil**
  (`Dub Vulpes-0.2.1-portable.zip`, win-unpacked + LEIA-ME.txt — extrair e
  rodar `dub-volpes.exe`, sem instalar nada).

### ⚠️ `native:install --publish` REGENERA `nativephp/electron/`

O `InstallCommand` recopia o template do vendor por cima do projeto — as
customizações em `electron-builder.mjs`, `src/main/index.js` e `build/` **foram
perdidas uma vez** (o instalador assistido de 09/09 virou one-click de novo).
Depois de qualquer `native:install --publish`, reaplicar: `git`-não-temos —
guardar cópia em `docs/branding/` ou refazer os passos desta seção (o
`installer.nsh` e os assets em `build/` sobrevivem se o diretório não for
apagado, mas confira).

### Notas de idioma

- O diálogo de idioma só traduz o assistente; o Termo/Política seguem em pt
  até a revisão jurídica das traduções (os arquivos avisam no cabeçalho).
- Instalação silenciosa (CI/teste): `setup.exe /S` pula o assistente.

## Assinatura de código (futuro)

Sem assinatura, o SmartScreen avisará ao instalar (normal em dev). Para
assinar com Azure Trusted Signing, defina no `.env` de build:

```
AZURE_TENANT_ID=...
AZURE_CLIENT_ID=...
AZURE_CLIENT_SECRET=...
NATIVEPHP_AZURE_PUBLISHER_NAME=...
NATIVEPHP_AZURE_ENDPOINT=...
NATIVEPHP_AZURE_CODE_SIGNING_ACCOUNT_NAME=...
NATIVEPHP_AZURE_CERTIFICATE_PROFILE_NAME=...
```

## Fora do escopo agora → **T7 REATIVADA (04/10/2026)**

O escopo abaixo agora tem spec própria com marcos M1–M6:
[docs/tasks/T7-desktop-autossuficiente.md](tasks/T7-desktop-autossuficiente.md).
**M1 concluído** (04/10/2026): `FISHDUB_PYTHON` fora do pacote
(`cleanup_env_keys`) e `artisan optimize` tenta uma vez por versão no boot
(`electron-plugin/src/server/php.ts` — instalações per-machine em Program
Files têm bootstrap/cache read-only; o erro "Permission denied" repetia em
todo boot). Auto-update, assinatura efetiva e mac/linux continuam para a
sequência da T7.

## O `.env` do pacote nasce do `.env.example` (28/11/2026)

O `cleanEnvFile` do vendor só REMOVE as chaves de `cleanup_env_keys` — o resto
do `.env` de dev ia inteiro no instalador, e foi assim que `DB_PASSWORD` do
Postgres local e o caminho `C:/wamp64/...` foram públicos nos instaladores
0.2.5/0.2.6 (0.2.6 já não levava `APP_KEY`; ambos foram removidos do GitHub).

O hook `beforePack` do `electron-builder.mjs` agora **substitui** o
`build/app/.env` por um derivado do `.env.example`: sem
`APP_ENV/APP_KEY/APP_DEBUG/APP_URL` (defaults do framework; a janela aponta
para o servidor interno), LOG com os defaults do vendor e os `NATIVEPHP_*` do
build em curso preservados. **Nunca colocar valor de máquina no
`.env.example`** — é o template do que todo usuário recebe. A chave de
criptografia continua por máquina (`App\Support\NativeAppKey`, key:generate do
dev rota em 28/11/2026 por causa do vazamento).
