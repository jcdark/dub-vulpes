# Plano de Migração Full-TS — Electron (main Node/TypeScript) + React SPA

> **[SUPERADO — 31/10/2026]** Decisão do dono: **Electron/Node está fora**
> ("não quero mais Electron/Node; preciso de uma linguagem desktop"). O alvo
> passou a ser **Tauri + Rust** — ver `ESTUDO_MIGRACAO_LINGUAGEM.md` (§4 e §5,
> com plano em sprints). Este documento permanece como referência histórica:
> o inventário (§2) e as lições de execução/risco continuam válidos para a
> migração Tauri; as decisões D1/D3/D4 e as fases F0–F6 **não**.

> **Escopo:** plano para eliminar o PHP do pacote desktop, movendo toda a camada
> Laravel (API, banco, jobs, storage, orquestração de IA) para o **main process
> do Electron em Node/TypeScript**, com o React atual virando **SPA pura**. Os
> sidecars Python de IA **não mudam**. Documento de ROADMAP — a execução é por
> fases, uma por sessão, conforme §7.
>
> **Data:** 2026-10-04 (análise pedida pelo dono: "hoje o sistema roda em PHP +
> React, teria como transformar ele 100% em React e na compilação ser só um
> compilado de React?") · **Documentos-irmãos:** `ROTEIRO_EVOLUCAO.md`,
> `ANALISE_DESKTOP.md`
>
> **Decisão do dono (04/10/2026):** a distribuição via **Pinokio** acontece
> **somente após a conclusão desta migração (pós-F6), sem PHP em nenhum
> momento** — o launcher Pinokio será 100% Node/TS. Proposta de launcher com
> PHP portable (Estratégia E do `ANALISE_DESKTOP.md`) foi recusada/adiada.

---

## 0. O que "100% React" significa — e o que nunca deixa de existir

Duas perguntas diferentes, respostas diferentes:

1. **"O build pode ser só o bundle React?"** — No sentido literal, **não**. Os
   modelos de IA (WhisperX, Chatterbox, OmniVoice, Seed-VC, Demucs) rodam em
   Python + CUDA e não existem em WebAssembly; o ffmpeg é binário nativo; vídeo
   de meia hora não cabe nas cotas de storage do navegador. **Sempre haverá um
   host nativo** que spawn processos — hoje é o Electron do NativePHP + runtime
   PHP embutido; no alvo, é o mesmo Electron com main process em TS.

2. **"O PHP pode ser eliminado?"** — **Sim, é viável**, e a arquitetura atual
   já ajuda: **toda a inferência de IA já vive fora do PHP**, em 5 sidecars HTTP
   locais (ai-runner :8765, Fish Speech :8086/:8087, Seed-VC :8766, OmniVoice
   :8767). O PHP só orquestra: valida, persiste, planeja etapas, chama ffmpeg e
   chama os sidecars. É exatamente essa camada que migra para TS.

**Ganhos esperados:** instalador muito mais simples (sem runtime PHP, sem
`native:install`/publish — a parte mais espinhosa do pipeline NSIS atual), boot
mais rápido (sem servidor PHP/migrations no startup), **uma linguagem só no
código do app** (TS — relevante para contribuidores GPL), auto-update via
`electron-updater`, e sem servidor HTTP para o próprio app.

**Custos honestos:** reescrita da camada de negócio inteira (inventário no §3)
com risco de regressão sobre um sistema que acabou de estabilizar (T0–T9,
209 testes verdes, instalador 0.2.x validado). A migração só compensa quando o
produto estiver maduro e a execução for por fases (§5), nunca big-bang.

---

## 1. Arquitetura alvo

```
┌────────────────────────── Electron ──────────────────────────┐
│                                                              │
│  Renderer (React 18, SPA pura, Vite build)                   │
│   - Componentes/i18n/tema REUTILIZADOS do app atual          │
│   - Sem Inertia: TanStack Query + cliente IPC tipado (zod)   │
│        │  ipcRenderer.invoke / eventos de progresso          │
│        ▼                                                     │
│  Main process (Node + TypeScript) = o "backend"              │
│   - API IPC (port das 116 rotas, agrupada por domínio)       │
│   - SQLite via better-sqlite3 (MESMO schema, §4-D2)          │
│   - Fila de jobs in-process persistida no banco              │
│   - Storage: fs direto + protocol:// custom com Range        │
│   - ffmpeg/ffprobe, spawn de sidecars, supervisor            │
│   - Secrets via Electron safeStorage (substitui crypt)       │
│   - Auto-update via electron-updater                         │
│        │ spawn (HTTP localhost, inalterado)                  │
│        ▼                                                     │
│  Sidecars Python: ai-runner · fish-speech · seed-vc ·        │
│  omnivoice · audio-split (demucs) — ZERO mudanças            │
└──────────────────────────────────────────────────────────────┘
```

| Papel do Laravel hoje | Destino no alvo |
|---|---|
| 116 rotas web + controllers | Handlers IPC tipados, agrupados por domínio |
| Eloquent + 44 migrations | better-sqlite3 + repositórios TS, schema idêntico |
| Queue database + 10 jobs | Fila in-process persistida no próprio SQLite |
| Session auth + Spatie roles | Conta local (desktop-first) + papéis no banco |
| `crypt` de settings/BYOK | Electron `safeStorage` |
| Disco `public` servido por rota PHP | `fs` + `protocol://` custom (Range nativo) |
| Storage facade / tmp patterns | Utilitário próprio (mesmos padrões de tmp/cleanup) |
| Ziggy `route()` / `usePage()` / `router.*` | Cliente IPC + TanStack Query + router SPA |
| Log Viewer (web) | Log em arquivo + janela de logs no app |

---

## 2. Inventário de migração (levantado em 04/10/2026)

**Backend (`app/`):** 94 classes, ~116 rotas.

- **Jobs (10):** `GenerateClipAudio`, `ConvertClipVoiceSts`, `GenerateTtsAudio`,
  `SplitClipStems`, `SplitAudioStems`, `MixdownChapterAudio`,
  `ExportTrackAudio`, `ExportChapterVideo`, `TranscribeChapterAudio`,
  `BootDedicatedServer`.
- **Services principais:** `TtsManager` + 8 providers TTS (Chatterbox,
  FishAudio, ElevenLabs, FishSpeech V1/V2, OmniVoice, Qwen3, Cloud),
  `StsManager` (ChatterboxVC, Seed-VC), `GenerationStepPlanner`,
  `LocalServerSupervisor`, `EngineResidency`, `LocalModelManager`,
  `HardwareStatus`, `AudioProbe`, `ChapterAudioMix`, `ClipHistory`,
  `SubtitleParser`, `SettingsRepository`, `EngineCredentials`, `FishAudioApi`,
  ElevenLabs client, `GoogleDriveService`.
- **Commands artisan (6):** `fish:runner`, `fish:seedvc`, `fish:omnivoice`,
  `fish:speech`, `fish:engines` (+install-all), `fish:env` → viram boot do
  supervisor no main process.
- **Migrations:** 44 (SQLite no desktop; schema é o contrato — §4-D2).
- **Testes:** 41 arquivos / 209 testes — viram a ESPECIFICAÇÃO do port (§7).

**Frontend (`resources/js`):** 82 arquivos. A UI é reutilizada; o que muda é o
wiring Inertia (`usePage`, `router`, Ziggy `route()`, props de página →
TanStack Query + cliente IPC). Arquivos mais pesados: `Editor.tsx` (~1.7k
linhas), `Timeline.tsx` (~1.1k), `Tts/Index.tsx`, `Settings/Engines.tsx`.

**Inalterados:** 5 sidecars Python (HTTP), `gpu-policy.json`, ffmpeg/ffprobe,
catálogo de emoções, locales JSON (5 idiomas), instalador NSIS assets
(licenças, splash, kill-app — reusados na F5).

---

## 3. Decisões de projeto FECHADAS

- **D1 — Electron, não Tauri (por ora).** Reaproveita o shell existente do
  `nativephp/electron` (splash, kill-app, builder config), evita Rust no meio
  e usa o mesmo runtime JS do app. Tauri (binários menores) fica como
  avaliação futura DEPOIS do cutover, se tamanho de binário virar dor.
- **D2 — MESMO schema do banco.** As 44 migrations são portadas 1:1 para o
  runner TS. Isso torna a migração de dados do usuário trivial (copiar o
  SQLite + pasta de storage do `%APPDATA%\fishDub`) e permite A/B entre o app
  atual e o novo durante toda a transição.
- **D3 — IPC tipado com zod, sem HTTP.** Contratos compartilhados
  main↔renderer (equivalente a tRPC sobre IPC). Nada de servidor HTTP para o
  app — superfície de ataque menor e sem portas para gerenciar.
- **D4 — Fila de jobs in-process persistida.** Port 1:1 dos 10 jobs (mesmos
  timeout/finally/cleanup, aprendizados do Windows/AV). Progresso via eventos
  de IPC push (hoje é polling HTTP a cada 2–3s).
- **D5 — Sidecars Python intocados.** Mesmos contratos `/healthz`, `/models/*`,
  TTS/STS/voice-design. O supervisor TS apenas spawn/monitora.
- **D6 — Segredos via `safeStorage`.** Mesma precedência de hoje
  (Configurações → env → fallback global).
- **D7 — Testes como especificação.** Os 209 testes PHPUnit são o contrato de
  comportamento; cada fase porta os testes do seu domínio para vitest ANTES de
  dar a fase por concluída.

---

## 4. Fases (1 dev; total estimado **15–22 semanas**)

Cada fase termina com **o app utilizável** e um commit próprio. Nada de
branch eterno.

### F0 — Fundações (2–3 sem)
- Scaffold Electron + Vite + TS sobre o shell do `nativephp/electron`;
  separação main/renderer; contrato IPC tipado (zod) + bridge segura
  (contextBridge, sem nodeIntegration no renderer).
- SQLite (better-sqlite3) + runner de migrations (port 1:1 das 44);
  `safeStorage` para settings/secrets; logging em arquivo; i18n (mesmos
  JSONs); padrões de tmp/cleanup (herdados do pipeline atual).
- **Entregável:** shell abre, banco migrado, settings round-trip, smoke de IPC.
- **Verificação:** vitest de migrations (schema idêntico ao SQLite atual) +
  round-trip de secrets.

### F1 — Domínio + CRUD (3–4 sem)
- Entidades e repositórios TS: projects, chapters, tracks/clips, generations,
  histories, reference voices, voices locais, emotions, voice descriptors,
  TTS books/audios, users/papéis (conta local).
- Port das rotas CRUD (maioria das 116) para handlers IPC; telas básicas
  (Dashboard, Projects, Emotions, Admin/Users desktop) no cliente IPC.
- **Entregável:** gestão completa de projetos/faixas sem PHP.
- **Verificação:** vitest de repositórios + smoke manual das telas.

### F2 — Pipeline de mídia (3–4 sem)
- ffmpeg/ffprobe (AudioProbe, extração de áudio, mixdown, export de áudio e
  vídeo, resolução de binário via config — lição `FISHDUB_FFMPEG`).
- Imports via file picker (fim do upload HTTP); streaming de vídeo via
  `protocol://` com Range (mais simples que a rota PHP atual).
- Fila de jobs in-process (D4) com progresso via IPC push; port dos jobs
  `ExportTrackAudio`, `MixdownChapterAudio`, `ExportChapterVideo`,
  `SplitClipStems`/`SplitAudioStems` (demucs via sidecar audio-split).
- **Entregável:** importar vídeo, gerar/exportar/mixar/stems sem PHP.
- **Verificação:** vitest dos jobs (com fixtures reais curtas) + manual.

### F3 — Orquestração de IA (2–3 sem)
- Supervisor TS dos sidecars (port de `LocalServerSupervisor` +
  `EngineResidency` + `gpu-policy.json` + boot timeouts);
  `GenerationStepPlanner` e `LocalModelManager`.
- Flows de geração: generate/regenerate (TTS), convert (STS), transcrição
  (WhisperX); clientes Fish/ElevenLabs + BYOK em `safeStorage`.
- **Entregável:** pipeline completo de dublagem via sidecars.
- **Verificação:** vitest com sidecars fake (padrão do `fakeRunner()`) +
  manual com os sidecars reais.

### F4 — Vozes + backup (2–3 sem)
- Biblioteca de vozes de referência (CRUD + vínculo + "gerar de clip" —
  feature de 10/2026), voice design/clonagem (OmniVoice/Fish), import
  Fish/ElevenLabs, emotions/descriptores.
- Backup Google Drive (Drive REST no main process, OAuth loopback).
- **Entregável:** ecossistema de vozes + backup em paridade.
- **Verificação:** vitest (padrão `ReferenceVoiceTest`) + manual.

### F5 — Shell desktop + distribuição (2–3 sem)
- Instalador NSIS com electron-builder (reusar licenças/language selector/
  kill-app/limpeza do legado fishDub — as lições do pipeline atual);
  auto-update (`electron-updater`); assinatura (Azure Trusted Signing).
- **Ferramenta de migração de dados:** importar SQLite + storage do
  `%APPDATA%\fishDub` da instalação NativePHP (D2 torna isso cópia + validação
  de versão de schema).
- **Entregável:** instalador 1.0-alpha com importação de dados do app atual.
- **Verificação:** instalação limpa + instalação sobre app atual com dados.

### F6 — Cutover + limpeza (1–2 sem)
- Checklist de paridade funcional guiado pelos 209 testes (port vitest
  priorizado: geração, storage/paths, permissões); remoção de todo o PHP;
  docs (`BUILD_DESKTOP.md`, `DOCUMENTACAO_TECNICA.md`); release 1.0.
- **Entregável:** app full-TS publicado.
- **Verificação:** paridade checklist 100% + testes portados verdes.

---

## 5. Riscos × mitigações

| Risco | Mitigação |
|---|---|
| Big-bang / branch eterno | Fases independentes, cada uma termina utilizável; commits por fase |
| Regressão silenciosa | 209 testes = especificação; port por domínio ANTES do fim da fase (D7) |
| Dados dos usuários | Schema idêntico (D2) + ferramenta de import na F5; A/B possível até o cutover |
| Comportamento implícito do Eloquent/Inertia | Port 1:1 das queries; nada de "melhorar no meio" — refatorar só pós-cutover |
| Windows (AV, travas de tmp, caminhos) | Padrões já documentados (tmp + retry de rmdir, binários via config) |
| Scope creep | Refactors de UI (Timeline etc.) ficam PROIBIDOS durante a migração |
| Motivação esfriar | F0–F2 já entregam valor isolado (base própria); pode pausar entre fases |

---

## 6. O que fica de FORA (não fazer nesta migração)

- Qualquer servidor/multiusuário/telemetria — viola o modelo GPL 100% local
  (ver docs legais v2.0).
- Tauri/Rust, novos motores de IA, novos recursos de produto — cutover primeiro.
- Reescrita visual/UX — o React atual é reutilizado como está.

## 7. Regras de execução

1. **Uma fase por sessão** (mesmo padrão de `docs/tasks/`): abrir a sessão com
   "Execute a fase Fn de `docs/MIGRACAO_FULL_TS.md`"; só iniciar a seguinte
   com a verificação da anterior verde.
2. Portar os testes do domínio **antes** de fechar a fase (D7).
3. Commit por fase: `refactor(full-ts): F<n> — <título>`.
4. O app NativePHP atual continua sendo o produto de referência até a F6;
   releases normais continuam saindo dele durante toda a migração.
