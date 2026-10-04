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

## Escopo por marcos

### M1 — Env limpo + boot sem Permission denied ✅ (04/10/2026)

- [x] `FISHDUB_PYTHON` em `cleanup_env_keys`
      (`config/nativephp.php`) — a venv do dev nunca mais viaja no pacote;
- [x] `nativephp/electron/electron-plugin/src/server/php.ts`: optimize tenta
      **uma vez por versão** (`shouldAttemptOptimize`) e marca
      `optimized_version` independente do resultado (src editado; regenerar
      `dist` com `npm run plugin:build` — o `dist/` é gitignored e o bundle
      do main (`out/main`) embala `electron-plugin/dist` via alias `#plugin`).

### M2 — FFmpeg/ffprobe embutidos

- Script de fetch (`scripts/fetch-ffmpeg.php`, idempotente) baixa build
  estático win-x64 (gyan.dev "essentials" ou BtbN) e extrai
  `ffmpeg.exe`/`ffprobe.exe` para `resources/bin/ffmpeg/` (NÃO entrar em
  `cleanup_exclude_files`; o instalador cresce ~100–170 MB).
- `config/fishdub.php`: cadeia de resolução `FISHDUB_FFMPEG` (dev) →
  embutido (`base_path('resources/bin/ffmpeg/...')` se existir) → `'ffmpeg'`
  (PATH). Idem ffprobe.
- Refatorar os call sites hardcoded para a config (convenção já escrita em
  `docs/tasks/README.md`): `TtsController.php:358`, `ChapterController.php:552,578`,
  `ConvertClipVoiceSts.php:136`, `ExportChapterVideo.php:77,177`,
  `MixdownChapterAudio.php:73`, `ExportTrackAudio.php:73,127,155,173`,
  `GenerateClipAudio.php:280`, `GenerateTtsAudio.php:224`,
  `OmnivoiceProvider.php:93`, `QwenTtsProvider.php:91`,
  `ChatterboxProvider.php:110`, `MediaCodecs.php:208` (conferir ao abrir).
- Spawns Python (jobs, `fish:*`, `LocalServerSupervisor`, boot do runner)
  passam `PATH` com o diretório do ffmpeg embutido na frente (`audio-split.py`
  lê ffmpeg do PATH).

### M3 — Runtime Python embutido

- Script de fetch baixa **python-build-standalone 3.11** (install_only,
  win-x64, ~45 MB zip) e extrai para `resources/python-runtime/` com
  `python.exe` na raiz — a convenção que `NativeAppServiceProvider` já lê
  para subir o ai-runner.
- `config('fishdub.python')`: cadeia `FISHDUB_PYTHON` (dev) →
  `resources/python-runtime/python.exe` (se existir) → `'python'` (PATH).
- `fish:env --install` e `setup_engines.py` passam a nascer do runtime
  embutido no pacote (venvs de engines usam `sys.executable` — resolve sozinho
  uma vez que o interpretante correto seja usado).
- `LocalServerSupervisor`/`config('fishdub.php_binary')`: no EXE resolver
  pelo `PHP_BINARY` (o php empacotado em execução) em vez da descoberta por
  WAMP/httpd.
- Overlays cuda/dml/cpu do `setup_env.py` continuam válidos; DirectML/CPU
  cobrem máquinas sem NVIDIA.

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
