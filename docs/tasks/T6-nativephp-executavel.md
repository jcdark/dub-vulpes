# Task T6 — NativePHP (última versão) e estrutura de compilação do executável

> **Depende de:** T5 idealmente (mínimo T0A–T4 concluídas) · **Item do pedido:** empacotamento desktop · **Fase do roteiro:** F7 (§12) · **Doc-irmã:** `docs/ANALISE_DESKTOP.md`
> **Estado verificado em 04/09/2026:** NativePHP **desktop v2** — suporte a **Laravel 13.x** adicionado na release de 21/05/2026 (fonte: [Release Notes](https://nativephp.com/docs/desktop/2/getting-started/releasenotes)). Requisitos: **PHP 8.3+, Laravel 11+, Node 22+, Windows 10+** (Electron 38). Pacote composer: **`nativephp/desktop`**.

## Objetivo

Integrar o NativePHP desktop v2 ao fishDub e montar o pipeline de compilação do
executável Windows: `php artisan native:build win` gera um instalador que abre o
app completo (login, projetos, editor, transcrição, TTS Fish) com banco SQLite
embutido e o worker de fila rodando como processo filho. O runtime Python/modelos
locais **não** entram no instalador nesta task (downloads on-demand = T7
futura) — a estrutura já prevê o boot do sidecar quando ele existir, com
degradação graciosa quando não existir.

## Contexto do projeto (estado atual — após T0A–T5)

- Laravel 13.17 / PHP 8.3 / Inertia 2 + React 18 / Vite 8 / Tailwind 3 — dentro
  dos requisitos do NativePHP v2. **Node 22+ é pré-requisito novo** (conferir
  `node -v` na máquina de build).
- Banco dev = PostgreSQL; desktop = **SQLite criado pelo NativePHP** em
  `{appdata}/{app_id}/database/database.sqlite`, com migrations rodando
  automaticamente quando a versão do app muda (comportamento do v2 — ver
  [Building](https://nativephp.com/docs/desktop/2/publishing/building)). As
  migrations do projeto são agnósticas (convenção do README de tasks).
- Processos que o app precisa rodar no desktop:
  1. **`queue:work`** (fila `database` — split/transcrição/geração/mixdown
     dependem dela; hoje é terminal manual).
  2. **ai-runner** (sidecar FastAPI da T4, porta `config('fishdub.runner_url')`)
     — só quando houver runtime Python disponível na máquina.
- `LocalModelManager` (T4) já trata runner fora do ar com mensagem amigável —
  no desktop a mensagem precisa refletir "runtime não instalado" (T7).
- FFmpeg/ffprobe são invocados pelo PATH — no desktop viram requisito de sistema
  OU binário embutido (decisão: nesta task, **documentar como pré-requisito**;
  embutir fica para T7 junto do runtime Python).
- Segredos: `.env` não vai para o build; no desktop o `FISH_API_KEY` global não
  existe — o app já suporta o caminho por usuário quando chegar (roadmap F6).

## Escopo

### 1. Instalação do NativePHP

```bash
composer require nativephp/desktop
php artisan native:install
```

- O installer publica o provider, cria `config/nativephp.php`, adiciona o script
  composer `native:dev` e registra `native:install` no `post-update-cmd`
  ([Installation](https://nativephp.com/docs/desktop/2/getting-started/installation)).
- **Não** usar `--publish` (exportar o projeto Electron para `nativephp/electron`)
  nesta task — só se ícone/splash exigirem; anotar o trade-off (cherry-pick após
  updates) no `docs/BUILD_DESKTOP.md`.
- Conferir `package.json`: engines Node `>=22`; rodar `npm install` se o installer
  tocar o frontend.

### 2. `config/nativephp.php` + identidade do app

- `app_id`: `br.com.fishdub.desktop` (via `NATIVEPHP_APP_ID` no `.env.example`) —
  define a pasta `%APPDATA%` com o banco (padrão do v2).
- `name`: "fishDub" · `version`: `0.1.0` (incrementar a cada build — **as
  migrations só rodam na máquina do usuário quando a versão muda**).
- Ícone: preparar `resources/nativephp/icon.png` (1024×1024, fundo transparente,
  o peixe/wordmark do produto) e configurar conforme a doc de ícones do v2.
- `prebuild`: `['npm run build']` (o frontend precisa estar compilado dentro do
  pacote). Avaliar `php artisan optimize` somente se não conflitar com o env do
  runtime nativo (testar; senão deixar de fora).

### 3. Provider de boot nativo + processos filhos

Criar `app/Providers/NativeAppServiceProvider.php` (registrado só em contexto
nativo — guard igual ao exemplo da doc), que:

1. No evento de boot do app (confirmar a classe exata na doc v2 — os namespaces
   `Native\Desktop\...` podem variar entre 2.x), inicia:
   - **Worker da fila**:
     `ChildProcess::artisan('queue:work', alias: 'queue-worker', persistent: true)`
     ([ChildProcess](https://nativephp.com/docs/desktop/2/digging-deeper/child-processes) —
     facade `Native\Desktop\Facades\ChildProcess`; `persistent` reinicia em crash).
   - **ai-runner (condicional)**: se existir runtime Python configurado
     (`config('fishdub.python')` resolvendo para um executável presente),
     `ChildProcess::start([python, '-m', 'uvicorn', 'ai_runner.main:app',
     '--host', '127.0.0.1', '--port', '8765'], alias: 'ai-runner', cwd:
     <caminho do ai_runner no app>, env: {FISHDUB_MODELS_DIR, FISHDUB_ENV_PROFILE,
     HF_HOME}, persistent: true)`. Se não existir: **não inicia** e marca um flag
     de ambiente (cache `fishdub.runner_available=false`) — engines locais
     mostram aviso amigável via o `RunnerUnavailableException` existente (T4),
     cuja mensagem no desktop deve ser "Runtime Python não instalado (disponível
     em uma próxima atualização)" — tornar o texto config-driven.
2. Listeners de `ProcessExited`/`ErrorReceived` (classes `Native\Desktop\Events\ChildProcess\*`):
   log estruturado +, em `ProcessExited` do runner/worker não-persistente,
   notificação na UI (banner) — `persistent: true` cobre o restart.
3. No encerramento do app: `ChildProcess::stop(...)` dos aliases (graceful),
   garantindo que nenhum python/node fique órfão.

### 4. Banco de dados e ambiente do runtime

- Confirmar no v2 como o app aponta o SQLite (`{appdata}/database/database.sqlite`
  automático pelo app_id). Ajustar `.env.example`/config para o desktop não herdar
  o `DB_CONNECTION=pgsql` do dev (o build usa `.env` próprio de produção —
  definir `DB_CONNECTION=sqlite`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`,
  `CACHE_STORE=database`, `FISHDUB_RUNNER_URL=http://127.0.0.1:8765`).
- Rodar `php artisan migrate:fresh --seed` num SQLite limpo localmente e corrigir
  qualquer SQL específico de pgsql que aparecer (convenção: agnóstico).
- Arquivos do usuário (discos `public`): no desktop os paths de storage ficam no
  appdata do usuário — mapear via config quando em contexto nativo (seguir a doc
  de Files/Storage do v2) e **validar que URLs de storage** (avatars, players de
  áudio do editor, downloads de export/SRT) funcionam dentro do Electron.

### 5. Build do executável Windows

- Pipeline: `php artisan native:build win` na própria máquina Windows (cross-compile
  não é necessário aqui). Saída: instalador Electron (NSIS) + executável.
- **Não assinado na primeira build** (esperar aviso SmartScreen; documentar no
  `docs/BUILD_DESKTOP.md`). Para o futuro: Azure Trusted Signing com as env vars
  `AZURE_TENANT_ID/AZURE_CLIENT_ID/AZURE_CLIENT_SECRET/NATIVEPHP_AZURE_*`
  (doc Building) — deixar placeholders no `.env.example` comentados.
- Smoke test do instalador em uma máquina/VM limpa SEM PHP/Composer/Node: instalar,
  abrir, registrar usuário (SQLite novo), criar projeto, importar SRT, gerar voz
  Fish (precisa de `FISH_API_KEY` no build ou chave por usuário quando existir),
  exportar mixdown (valida queue-worker + FFmpeg pré-requisito + paths de storage).

### 6. `docs/BUILD_DESKTOP.md` (novo)

Pré-requisitos de build (Node 22+, PHP 8.3+, Windows 10+), passos (install →
config → `native:run` dev → `native:build win`), versionamento/migrations
automáticas, pré-requisitos de runtime do usuário (FFmpeg no PATH; GPU NVIDIA
opcional; runtime Python = T7), assinatura (Azure Trusted Signing), troubleshooting
(SmartScreen, appdata/limpeza `%APPDATA%/br.com.fishdub.desktop`, logs do Electron),
e o roadmap do T7 (runtime Python on-demand, modelos, splash de GPU, auto-update).

### 7. Testes

- Feature: provider de boot — testável só parcialmente em web (guard desabilita
  fora do nativo); cobrir com unit os helpers de decisão (`shouldStartRunner`,
  mensagem config-driven do runner indisponível).
- Smoke manual documentado no `BUILD_DESKTOP.md` (checklist do instalador limpo)
  — é o critério principal desta task.

## Fora de escopo (T7 — registrar no README de tasks)

Bundling/on-demand do runtime Python (python-build-standalone/micromamba) ·
downloads de modelos com splash e perfis lite/core/full · detecção de GPU no
primeiro run (nvidia-smi → perfil) · embutir FFmpeg · auto-update + canal de
publicação · assinatura de código efetiva (só a estrutura/env vars) · build mac/linux ·
licenciamento Free×Premium no boot do desktop (F6).

## Critérios de aceite

- [ ] `php artisan native:run` abre o app em modo dev (janela Electron) com login
      funcionando em SQLite, sem depender do Postgres do dev.
- [ ] `php artisan native:build win` produz instalador; instalar em máquina limpa
      (sem PHP/Node) e o app abre.
- [ ] No app instalado: registrar usuário → criar projeto/capítulo → importar SRT
      → gerar voz Fish → mixdown baixa o FLAC (prova que queue-worker roda como
      ChildProcess e FFmpeg/paths funcionam).
- [ ] Sem runtime Python na máquina: abrir o editor não quebra; gerar com engine
      local mostra o aviso amigável (não stacktrace) — Fish segue funcionando.
- [ ] Fechar o app encerra queue-worker e ai-runner (sem processos órfãos no
      Gerenciador de Tarefas).
- [ ] Bump de `version` no config roda migrations novas na próxima abertura
      (validar incrementando uma migration dummy em ambiente de teste).
- [ ] `php artisan test` + `vendor/bin/pint` verdes (sem quebrar a suite web).

## Verificação

```bash
node -v                      # >= 22
composer require nativephp/desktop && php artisan native:install
php artisan native:run       # dev em janela
php artisan native:build win # instalador em dist/
# checklist da máquina limpa em docs/BUILD_DESKTOP.md
php artisan test && vendor/bin/pint
```

## Referências (verificadas em 04/09/2026)

- [Release Notes v2](https://nativephp.com/docs/desktop/2/getting-started/releasenotes) — Laravel 13.x em 21/05/2026; Electron 38; Symfony 8.
- [Installation](https://nativephp.com/docs/desktop/2/getting-started/installation) — `composer require nativephp/desktop`, `native:install`, `native:run`; Node 22+.
- [Building](https://nativephp.com/docs/desktop/2/publishing/building) — `native:build [win|mac|linux]`, prebuild/postbuild, versionamento/migrations, Azure Trusted Signing.
- [Child Processes](https://nativephp.com/docs/desktop/2/digging-deeper/child-processes) — facade `Native\Desktop\Facades\ChildProcess`, `artisan()/start()/persistent`, eventos.
- [Support Policy](https://nativephp.com/docs/desktop/2/getting-started/support-policy) — duas últimas majors de Laravel.
