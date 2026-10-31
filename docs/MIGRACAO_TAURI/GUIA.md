# GUIA — Migração Tauri + Rust (referência técnica)

> Como executar as etapas do PLANO.md. Os exemplos de crates/comandos são o
> padrão acordado — desvios viram ADR no §8.

## 1. Arquitetura alvo

```
┌──────────────────────── Tauri 2 ─────────────────────────┐
│  Renderer (WebView do SO)                                │
│   React 18 + TS + Vite — portado do atual                │
│   - TanStack Query + cliente invoke tipado (zod)         │
│   - appAlert/appConfirm do design system (R7)            │
│        │  invoke('<dominio>_<acao>', payload)            │
│        │  listen('job://progresso', …)                   │
│        ▼                                                 │
│  Core Rust (src-tauri) — toda a orquestração             │
│   - Commands #[tauri::command] por domínio (serde)       │
│   - rusqlite + runner de migrations (schema 1:1)         │
│   - Fila in-process persistida (tokio)                   │
│   - Supervisor dos sidecars + gpu-policy                 │
│   - ffmpeg/ffprobe via tokio::process                    │
│   - media:// custom protocol (Range/206)                 │
│   - keyring (DPAPI) para segredos                        │
│        │ HTTP localhost (inalterado)                     │
│        ▼                                                 │
│  Sidecars: ai-runner · fish-speech · seed-vc ·           │
│  omnivoice · audiocpp(Drama-3) · audio-split.py          │
└──────────────────────────────────────────────────────────┘
```

## 2. Checkout e ferramentas

- **[31/10/2026 — SUPERADO pela decisão do dono]** Não é mais clone/branch
  deste repo: a reescrita é o **projeto NOVO "Vulpes Desktop"**
  (`C:\wamp64\www\vulpes-desktop`) — docs de migração já transferidos e
  adaptados lá (AGENTS.md + docs/HANDOFF.md + docs/MIGRACAO/). Este guia
  segue válido como referência; a execução ocorre no projeto novo, onde o
  fishDub é apenas fonte de consulta read-only para o port.
- Instalar uma vez: **Rust stable** (rustup), **Tauri CLI** (`cargo install
  tauri-cli --version '^2'`), prereqs Linux (`libwebkit2gtk-4.1-dev` etc. —
  ver tauri v2 prerequisites).
- Scaffold: `cargo tauri init` dentro do scaffold Vite; `identifier`
  `com.fishdub.vulpes`; productName `Dub Vulpes`.

## 3. Árvore do projeto novo

```
dubvulpes-desktop/
├── src/                      # renderer React (portado)
│   ├── Components/  Pages/  Layouts/  locales/   # cópia 1:1 do atual
│   └── lib/ipc.ts            # cliente invoke tipado + TanStack Query
├── src-tauri/
│   ├── src/
│   │   ├── main.rs  lib.rs   # builder, plugins, single-instance
│   │   ├── commands/         # 1 módulo por domínio (projects.rs, clips.rs…)
│   │   ├── db/               # pool, runner de migrations/, repos/
│   │   ├── jobs/             # fila + 1 módulo por job
│   │   ├── sidecars/         # supervisor + clientes HTTP por sidecar
│   │   ├── media/            # ffmpeg wrapper + protocolo media://
│   │   ├── cloud/            # fish.rs, elevenlabs.rs, drive.rs
│   │   └── settings.rs       # settings + keyring
│   ├── migrations/           # 45 arquivos SQL portados (mesma ordem)
│   └── tauri.conf.json
└── package.json              # vitest, TanStack Query, zod
```

## 4. Banco de dados (S0.3, S1.1)

- Crate: **`rusqlite`** (bundled) — síncrono, chamado via
  `tauri::async_runtime::spawn_blocking` (padrão único, ver `db/pool.rs`).
  Async puro (sqlx) não compensa: o schema tem que ser idêntico e os testes
  in-memory ficam mais simples.
- Migrations: arquivos `.sql` numerados com os **mesmos timestamps** do
  Laravel (`2026_08_18_220000_…sql`) na ordem do `database/migrations`;
  tabela `_migrations(name TEXT PRIMARY KEY, ran_at TEXT)`; `PRAGMA
  user_version` = contagem (compatível com a leitura do app atual).
- **Teste de paridade (obrigatório):** abre o SQLite do app atual e o novo,
  compara `PRAGMA table_info`/índices de todas as tabelas — verde = port 1:1
  correto (R4).
- Repos: 1 struct por tabela-agregada, queries portadas 1:1 do Eloquent
  (incl. `orderBy`, soft behavior de `updated_at`, casts de JSON). Datas como
  `TEXT` ISO igual ao Laravel (`'2026-10-31 12:00:00'`).

## 4.5 Fila de jobs (S2.3)

- Tabela `jobs` própria (id, kind, payload JSON, status
  queued/running/done/failed, progress 0–100, error, timestamps) — espelha a
  semântica da queue database do Laravel.
- Worker: 1 task tokio consumindo por prioridade; cada `jobs/⟨kind⟩.rs`
  implementa `run(ctx, progress_cb)`; progresso publicado via
  `app_handle.emit("job://progresso", …)` (o front troca polling por `listen`).
- Tmp/cleanup: tudo sob `%LOCALAPPDATA%/DubVulpes/tmp/⟨job⟩-⟨id⟩/`; remoção
  com **retry + backoff** (lição do Windows: rmdir falha com AV/lock).

## 5. Sidecars, GPU e ffmpeg (S2, S3)

- Supervisor (port do `LocalServerSupervisor`): spawn dos sidecars com os
  MESMOS argumentos de hoje (`fish:runner` etc. viram funções em
  `sidecars/`), boot markers com debounce em `%LOCALAPPDATA%/DubVulpes/`,
  health polling (`/healthz`, `/health` do audiocpp) e restart automático.
- Dados de engines: manter `engines/` no mesmo esquema de diretórios
  (`engines/drama3`, `engines/fish-speech`… com `.venv` e `venvPython`
  equivalentes em `sidecars/paths.rs`). O S5.3 porta os instaladores por
  botão (downloads + slots de status como hoje).
- `gpu-policy.json`: mesmo arquivo, mesma semântica (casa GPU por NOME; o
  índice do nvidia-smi ≠ índice CUDA do torch).
- Clientes TTS/STS: reqwest com os contratos atuais. Drama-3 (audiocpp):
  **voice_ref sempre WAV mono 16 kHz** (`ffmpeg -ac 1 -ar 16000 -sample_fmt
  s16 -t 120`), `reference_text` obrigatório, `response_format: wav` →
  converter para mp3 (libmp3lame 128k), timeout 900s, retry 1× após
  auto-boot (lições c4cc6e4).
- ffmpeg: binário resolvido por (1) config do app, (2) env `FISHDUB_FFMPEG`,
  (3) embutido nos recursos, (4) PATH — mesma ordem de hoje.

## 6. Renderer e contratos (S1.3, R9)

- `lib/ipc.ts`: `invoke` com tipos zod gerados/verificados por domínio; erro
  do command chega como string — os handlers Rust retornam
  `Result<T, String>` com as **mesmas mensagens** dos handlers PHP (o front
  já as traduz/interpreta).
- Troca sistemática: `route('x.store')` → `invoke('x_store')`;
  `usePage().props` → props via command inicial `app_bootstrap` (user,
  locale, flags); Inertia `router.reload` → invalidação de query.
- Custom protocol `media://` (S2.2): registrar em `tauri.conf.json` +
  `register_uri_scheme_protocol`; responder **206** com `Content-Range`
  (seek na timeline exige — lição a4cef34); MIME por extensão.

## 7. Distribuição por SO (S5)

| SO | Bundle | Assinatura | Notas |
|---|---|---|---|
| Windows | NSIS | Azure Trusted Signing (decidir custo) | reusar kill-app/limpeza do legado; caminhos ≥260 chars (lição 0.2.4) |
| macOS | DMG (`aarch64`+`x86_64` ou universal) | Developer ID + notarização (US$ 99/ano — decidir) | sem assinatura: Gatekeeper bloqueia por padrão |
| Linux | AppImage + `.deb` | — | dependência `libwebkit2gtk` declarada no `.deb` |

- Build multiplataforma via GitHub Actions (`tauri-action`) — matriz dos 3
  SOs, publicando no release por tag.
- Updater: `tauri-plugin-updater` apontando para o `latest.json` do release.
- Recursos por plataforma (`tauri.conf.json` → `bundle.resources` com
  alvos-specific): python-runtime, ffmpeg/ffprobe embutidos; engines pesadas
  baixadas sob demanda (como hoje).

## 8. ADRs (decisões registradas durante a execução)

| # | Data | Decisão | Motivo |
|---|---|---|---|
| ADR-1 | 31/10/2026 | rusqlite (não sqlx) | schema 1:1 + testes in-memory simples |
| ADR-2 | 31/10/2026 | fila própria em tabela `jobs` | espelha a queue database do Laravel |
| ADR-3 | 31/10/2026 | checkout separado do Apache | REGRAS R1 — produto em operação |

## 9. CI (S0.5)

`.github/workflows/migracao.yml`: job `rust` (fmt, clippy `-D warnings`,
test) + job `web` (pnpm/npm ci, `tsc --noEmit`, `vitest run`) + build de
fumaça Windows (`tauri build --debug`) por PR. Multiplataforma completa só na
S5 (custo de runners).

## 10. Checklist de cutover (S6 — resumo)

1. Paridade: 123 rotas mapeadas para commands (tabela no PR do S6.1) —
   todas com teste ou verificação manual registrada.
2. 12 jobs rodando pela fila nova com progresso na UI.
3. Import de dados do app atual validado na máquina do dono (com backup).
4. Instaladores 3 SOs + updater funcionando.
5. Docs atualizadas + release 1.0 + branch promovida.
