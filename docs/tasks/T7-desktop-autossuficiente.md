# Task T7 — Instalador desktop autossuficiente (ffmpeg, runtime Python, engines sem git)

> **Reativada em 04/10/2026 por decisão do dono** ("a aplicação tem que ser
> instalável, independente do ambiente do usuário"). Antes estava reservada
> como "continuação desktop" do README de tasks.

## Objetivo

O instalador `Dub Vulpes-x.y.z-setup.exe` deve produzir um app **100%
funcional numa máquina Windows limpa** (sem PHP, Node, Python, git, ffmpeg ou
venv de dev), usando a stack atual (Laravel + NativePHP). A migração full-TS
(`MIGRACAO_FULL_TS.md`) NÃO elimina esta necessidade — os sidecars continuam
Python depois dela; tudo que for embutido aqui é herdado pelo F5.

## Motivação — incidente de 04/10/2026 (máquina do dono)

"Instalação automática dos motores locais" falhou para os 3 engines com
`No Python at 'C:\Users\jcdark\AppData\Local\Programs\Python\Python311\python.exe'`
(`engines-install.log` em `%APPDATA%\dub-vulpes\storage\logs`). Cadeia:

1. O `.env` empacotado levava `FISHDUB_PYTHON` apontando para a venv do dev
   (`C:\wamp64\www\fishDub\.venv-fishdub`) — não estava no
   `cleanup_env_keys` (ao contrário de `FISHDUB_FFMPEG/FFPROBE`, `a3509e7`);
2. Essa venv está morta: `pyvenv.cfg` aponta para um Python 3.11 na pasta de
   usuário antiga (`C:\Users\jcdark`, que não existe mais);
3. O token HF **não teve relação** com a falha (o install morre antes de
   usá-lo).

Bug adicional no mesmo dia: `artisan optimize` no boot tentava escrever em
`C:\Program Files\dub-vulpes\...` (instalação per-machine) → Permission
denied em **todo** boot (`laravel.log`), pois o bloco só marcava
`optimized_version` no sucesso.

### Regressões do teste real do 0.2.2 (04/10, noite) — corrigidas no 0.2.3

O dono testou o ciclo desinstalar→reinstalar do 0.2.2. O primeiro boot foi
funcional (token salvo, instalação dos motores disparou), mas **todo boot
seguinte morria na splash** com 403 em todas as requisições
(`PreventRegularBrowserAccess`, `laravel.log` às 22:03/22:05/22:12):

1. **Cache de config congelava valores voláteis** — a gate
   `shouldAttemptOptimize` (M1) roda `artisan optimize` 1×/versão, e o
   `config:cache` embute `NATIVEPHP_SECRET` e `NATIVEPHP_API_URL` no
   `bootstrap/cache/config.php`; ambos são **aleatórios por boot** no
   Electron (secret `generateRandomString(32)`, porta da API 4000–5000).
   Os boots seguintes autenticam com o secret novo contra o secret velho do
   cache → 403. O core NativePHP já re-otimizava **todo boot** por isso
   (comentário em `shouldOptimize()`: "we'll just rebuilt it every time").
   Fix em `php.ts`: `config:clear` **a cada boot** antes de subir o
   servidor; o `optimize` 1×/versão continua (rotas/views), mas o
   `config.php` que ele gerar vale só para o boot que o criou.
2. **Fish Speech V2 (S2-Pro ~16 GB) instalava junto com o V1** — typo na
   chave do flag em `FishEnginesInstallAllCommand::plan()`:
   `fish_speech_v{$version}` com `$version='v2'` virava `fish_speech_vv2`
   (dois "v"), o lookup caía no default `true` e o `enabled=false` nunca
   filtrava. Fix: `fish_speech_{$version}`. Testes em `EnginesInstallTest`:
   plano sem v2 (default) e com v2 (`enabled=true` → `both`).
3. **Desinstalador "em loop" ao apagar as engines** — o desinstalador do
   0.2.2 demorou dezenas de minutos com a barra congelada em
   "Excluir o arquivo: ...\app\en…" e sobraram 3 `.pyc`. Causa dupla:
   (a) o `RMDir /r $INSTDIR` do template do electron-builder
   (uninstaller.nsh:187) apaga as venvs das engines arquivo a arquivo
   (dezenas de milhares, bar congelada porque RMDir /r é uma única
   operação de progresso); (b) caminhos ≥260 chars
   (`__pycache__\*.pyc` a 260–272 chars) falham no NSIS (MAX_PATH),
   sobrando resíduo. Fix em `build/installer.nsh`: novo macro
   `customUnInstall` — em desinstalação REAL (sem `--updated`,
   detectado via `${GetParameters}`+`${GetOptions}`), apaga
   `resources\build\app\engines` com **robocopy /MIR de dir vazio**
   (rápido e long-path-safe, validado em teste local com árvore de
   279 chars) antes do RMDir /r do template; sobras, se houver, caem
   nele como rede de segurança. Upgrades (`--updated`) seguem o fluxo
   do template (atomicRMDir) — nota: as engines JÁ não sobrevivem a
   upgrade hoje (a árvore é movida e descartada); repensar isso no
   M4/M5 (candidato: mover engines para %APPDATA%). O `rd /s /q` do cmd
   NÃO serve (falha em ≥260, testado) e o `Remove-Item -LiteralPath
   '\\?\…'` do PowerShell 5.1 também não ("não é possível localizar a
   unidade"). Resíduo da máquina do dono foi removido manualmente
   (rm long-path-aware + limpeza de dirs vazios).

## Escopo por marcos

### M1 — Env limpo + boot sem Permission denied ✅ (04/10/2026)

- [x] `FISHDUB_PYTHON` em `cleanup_env_keys`
      (`config/nativephp.php`) — a venv do dev nunca mais viaja no pacote;
- [x] `nativephp/electron/electron-plugin/src/server/php.ts`: optimize tenta
      **uma vez por versão** (`shouldAttemptOptimize`) e marca
      `optimized_version` independente do resultado (src editado; regenerar
      `dist` com `npm run plugin:build` — o `dist/` é gitignored e o bundle
      do main (`out/main`) embala `electron-plugin/dist` via alias `#plugin`).

### M2 — FFmpeg/ffprobe embutidos — ✅ núcleo (04/10/2026)

Implementação (abordagem revisada — mais enxuta que o rascunho original):

- `scripts/fetch-media-bin.php` (idempotente, no `prebuild` do
  `native:build`): baixa build estático win-x64 do gyan.dev ("essentials") e
  extrai `ffmpeg.exe`/`ffprobe.exe` para `resources/bin/ffmpeg/`
  (~210 MB; binários gitignored).
- `nativephp/electron/src/main/index.js`: no boot do main, se existirem,
  entram **na frente do PATH** e viram env explícita (`FISHDUB_FFMPEG`/
  `FISHDUB_FFPROBE`) — servidor PHP, queue worker e qualquer filho herdam
  (os spawns do plugin fazem spread de `...process.env`). Isso cobre os
  call sites hardcoded de ffmpeg/ffprobe SEM refatorá-los e cobre o
  `audio-split.py` (que lê ffmpeg do PATH).
- Refatorar os ~20 call sites para `config('fishdub.ffmpeg')` segue como
  **M2b (limpeza opcional)** — convenção do projeto, não bloqueia a
  autossuficiência.

### M3 — Runtime Python embutido — ✅ núcleo (04/10/2026)

- `scripts/fetch-python-runtime.php` (idempotente, no `prebuild`): baixa o
  **CPython 3.11.9** (python-build-standalone, install_only win-x64, URL
  pinada; descoberta via API como fallback) e extrai para
  `resources/python-runtime/python.exe` — a convenção que
  `NativeAppServiceProvider::desktopPython()` já lia.
- Mesma injeção do `index.js`: `FISHDUB_PYTHON` + PATH →
  `config('fishdub.python')` do pacote aponta para o runtime embutido (sem
  depender do PATH do usuário, que pode ser Python 3.13/3.14 sem wheels de
  torch).
- `NativeAppServiceProvider::startAiRunner()` ganhou guard: em produção só
  sobe o sidecar quando `storage/app/env-profile.json` existe (o runtime
  embutido nasce sem as dependências do runner; sem o guard ele nasceria
  morto). O preparo da venv base é o M5.
- Venvs dos engines (`setup_engines.py`) nascem do interpretante resolvido
  (sys.executable) — com o FISHDUB_PYTHON embutido, ficam em Python 3.11
  compatível com os pins de torch.

### M4 — Engines sem git

- `resources/python/setup_engines.py`: trocar `git clone/checkout` por
  download de tarball do GitHub (`codeload.github.com/<owner>/<repo>/tar.gz/<rev>`,
  SHAs pinados mantidos) + extração com `tarfile`/`zipfile`.
- Dependências `git+https://...` (chatterbox, qwen-tts no requirements do
  ai-runner): baixar o tarball e instalar por caminho local (`pip install
  ./repo/`) — pip de git exige binário git.
- Aceite parcial: máquina limpa SEM git instala os 3 engines.

### M5 — Primeiro run assistido (downloads com progresso)

- Fluxo na UI existente (modal "Instalação automática dos motores locais" +
  Configurações → Engines/Hardware): criar venv base IA, instalar torch por
  perfil e baixar pesos com progresso/estágio legível, perfis **lite/core/full**;
- Estado "runner inativo" só enquanto a venv não existe; sem mortes silenciosas
  (falha de rede ⇒ estado tentável de novo, mensagem no modal).

### M6 — Build 0.2.2 + validação em máquina limpa

- Bump `NATIVEPHP_APP_VERSION`; `php artisan native:build win x64`;
- Instalar em máquina **limpa** (sem PHP/Node/Python/git/ffmpeg/venv) e rodar
  o smoke completo do BUILD_DESKTOP: importar vídeo → transcrever → TTS
  (nuvem Fish BYOK e local se GPU) → mixdown → export;
- Conferir que nada de dev vaza (appdata zerado, sem PostgreSQL, sem caminhos
  `C:\wamp64`/`jcdark` no `.env` do pacote).

## Fora de escopo

- Assinatura de código (Azure Trusted Signing) e auto-update (updater já tem
  config pronta) — fases seguintes da T7 original, mantidas no roteiro;
- Build mac/linux;
- Reabilitar Fish Speech V2 (segue `enabled=false`);
- Migração full-TS (F0–F6).

## Critérios de aceite

- [ ] M1: `.env` do pacote sem `FISHDUB_PYTHON`; log sem Permission denied
      repetido (uma tentativa por versão) — **atendido em código; validar no
      build 0.2.2 (M6)**;
- [ ] M2/M3: máquina limpa executa import → transcrição → export sem
      depender de PATH do usuário;
- [ ] M4: install dos engines funciona sem git;
- [ ] M5: progresso de downloads visível e retomável;
- [ ] M6: smoke completo verde na máquina limpa.

## Verificação

```bash
npm run plugin:build && npm run plugin:test   # no nativephp/electron (5 falhas pré-existentes conhecidas: api 4000, electronBuilder nome, notification GC)
vendor/bin/pint --test config/nativephp.php
php artisan test                              # 1 falha pré-existente: TtsScreenTest (tts.books.export) — fora desta task
grep -c FISHDUB_PYTHON "C:\Program Files\dub-vulpes\resources\build\app\.env"  # no M6: 0
```

## Referências

- `docs/BUILD_DESKTOP.md` (pipeline, armadilhas NSIS, `cleanup_*`);
- `config/nativephp.php` (`cleanup_env_keys`, `cleanup_exclude_files`);
- `nativephp/electron/electron-plugin/src/server/php.ts` (boot serveApp);
- `app/Providers/NativeAppServiceProvider.php` (runner + convenção `resources/python-runtime`);
- `docs/ANALISE_DESKTOP.md` (Estratégia A — micromamba/python-build-standalone);
- Incidente: `%APPDATA%\dub-vulpes\storage\logs\engines-install.log` (04/10/2026).
