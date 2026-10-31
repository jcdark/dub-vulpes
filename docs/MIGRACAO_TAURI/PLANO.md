# PLANO — Etapas da migração Tauri + Rust

> Estimativas para 1 dev assistido por IA (~17–25 semanas totais). Uma etapa
> por sessão (REGRAS R6). Marque `- [x]` + commit + data ao concluir.
> Inventário de origem (31/10/2026): 125 classes `app/`, 123 rotas, 12 jobs,
> 45 migrations, 48 arquivos de teste (264 verdes), 63 módulos TS/TSX,
> 5 sidecars.

---

## S0 — Fundações (3–4 semanas)

**Objetivo:** shell do app + banco + segredos + POC de mídia. Nada de produto
ainda — a base que todas as demais etapas usam.

- [ ] **S0.1 — Scaffold** (0,5 sem) — GUIA §2
  `create-tauri-app` no checkout separado; Vite + React 18 + TS; portar
  `AppLayout`, tema (dark), `Dialog.tsx` (appAlert/appConfirm — REGRAS R7),
  i18n (os mesmos JSONs de `resources/js/locales`); estrutura `src-tauri/`
  conforme GUIA §3. *Aceite: janela abre com layout + diálogo do design system.*
- [ ] **S0.2 — Commands core + segredos** (1 sem) — GUIA §4/§6
  `app_info`, `settings_get/settings_set` (tabela `settings` com `encrypted`),
  segredos via crate `keyring` (DPAPI no Windows); logging com `tracing` +
  arquivo rotativo em `%LOCALAPPDATA%/DubVulpes/logs`. *Aceite: round-trip de
  setting criptografado + segredo no cofre do SO, sobrevivem a reinício.*
- [ ] **S0.3 — SQLite + migrations** (1–1,5 sem) — GUIA §4
  `rusqlite` + runner próprio; port 1:1 das 45 migrations; teste de paridade
  de schema (`PRAGMA table_info` de cada tabela vs o SQLite do app atual).
  *Aceite: banco criado do zero com schema idêntico; teste de paridade verde.*
- [ ] **S0.4 — POC de mídia nos 3 SOs** (0,5–1 sem) — GUIA §7
  `<video>` do WebView com H.264/AAC no Windows; documento do resultado e do
  plano B (preview via ffmpeg → canvas). *Aceite: POC documentada; se WebView
  falhar num SO, o plano B está decidido ANTES do S2.*
- [ ] **S0.5 — CI** (0,5 sem) — GUIA §9
  GitHub Actions: `cargo fmt/clippy/test` + `vitest run` + `tsc --noEmit`.
  *Aceite: CI verdes em PR da branch da migração.*

## S1 — Domínio + CRUD (3–4 semanas)

**Objetivo:** gestão completa (projetos, capítulos, tracks/clips, vozes,
emotions, users) sem PHP.

- [ ] **S1.1 — Repositórios Rust** (1,5 sem) — GUIA §4
  structs + repos por domínio (queries portadas 1:1 do Eloquent — REGRAS R2);
  testes `#[cfg(test)]` com SQLite in-memory (port dos testes de feature
  relevantes). *Aceite: repos verdes.*
- [ ] **S1.2 — Commands CRUD** (1 sem) — GUIA §4
  commands por domínio com serde; erros no formato `{error}`; contratos
  snake_case iguais aos campos atuais (R9). *Aceite: vitest de commands.*
- [ ] **S1.3 — Renderer no novo shell** (1–1,5 sem) — GUIA §6
  cliente `invoke` tipado + TanStack Query (substitui Inertia/Ziggy); portar
  telas Dashboard, Projects, Emotions, Settings básicas. *Aceite: criar/editar/
  excluir projeto→capítulo→track de ponta a ponta no app novo.*

## S2 — Pipeline de mídia (3–4 semanas)

**Objetivo:** importar, ouvir, exportar — o coração do editor sem IA.

- [ ] **S2.1 — ffmpeg/ffprobe** (0,5 sem) — GUIA §5
  wrapper `tokio::process`; resolução de binário (config/env/PATH — lição
  `FISHDUB_FFMPEG`); probe de duração/streams. *Aceite: testes com fixtures.*
- [ ] **S2.2 — Import de mídia + custom protocol** (1 sem) — GUIA §6
  file picker (`tauri-plugin-dialog`) + drag-drop; transcode de áudio para
  import; protocolo `media://` com **Range/206** (lição a4cef34 — seek na
  timeline quebra sem isso). *Aceite: vídeo importado com seek correto.*
- [ ] **S2.3 — Fila in-process persistida** (1 sem) — GUIA §4.5
  worker tokio + tabela `jobs` (estado/progresso/erro); progresso via evento
  Tauri (fim do polling HTTP); padrões de tmp/cleanup com retry (Windows).
  *Aceite: job sobrevive a reinício do app e retoma/falha limpo.*
- [ ] **S2.4 — Jobs de export/mix/stems** (1–1,5 sem) — GUIA §5
  port dos 12 jobs de mídia: `MixdownChapterAudio`, `ExportTrackAudio`,
  `ExportChapterVideo`, `SplitClipStems`/`SplitAudioStems` (via audio-split.py),
  `TranscribeChapterAudio` (WhisperX). *Aceite: export de capítulo (áudio e
  vídeo) idêntico ao atual nos testes com fixtures.*

## S3 — Orquestração de IA (3–4 semanas)

**Objetivo:** gerar áudio (TTS), converter voz (STS) e transcrever com os
sidecars reais.

- [ ] **S3.1 — Supervisor de sidecars** (1 sem) — GUIA §5
  spawn/health/restart com boot markers + debounce (port do
  `LocalServerSupervisor`, incluindo as lições de markers/timeout); engines em
  `%LOCALAPPDATA%/DubVulpes/engines` (ou import do diretório atual).
  *Aceite: sobe/derruba ai-runner, fish-speech, seedvc, omnivoice, drama3.*
- [ ] **S3.2 — GPU policy + residência + planner** (0,5–1 sem) — GUIA §5
  leitura do `gpu-policy.json`; `EngineResidency` (ejetar residente ao trocar);
  `GenerationStepPlanner` (etapas eject→load→tts). *Aceite: trocar de motor no
  card ejeta o anterior e carrega o escolhido.*
- [ ] **S3.3 — Clientes TTS/STS locais** (1 sem) — GUIA §5
  ai-runner, fish-speech v1/v2, seed-vc, omnivoice, **audiocpp Drama-3** com
  as lições duras ganhas: voice_ref SEMPRE WAV mono 16 kHz (transcode
  ffmpeg), `reference_text` obrigatório, timeout 900s + retry pós-boot.
  *Aceite: geração com Chatterbox, Drama-3 e Qwen3 no app novo.*
- [ ] **S3.4 — Nuvem + BYOK + vozes (fluxo)** (1 sem) — GUIA §5/§6
  FishAudioApi + ElevenLabs (curl→reqwest; atenção: Http::fake não cobre curl
  — os testes novos usam reqwest mockável); BYOK no keyring; fluxo de geração
  de clipe/capítulo end-to-end com auto-transcrição do clipe
  (`ensureForEngine`). *Aceite: dublar um capítulo pequeno de ponta a ponta.*

## S4 — Vozes + backup (2–3 semanas)

**Objetivo:** ecossistema de vozes em paridade + backup.

- [ ] **S4.1 — Vozes locais** (1 sem) — GUIA §6
  CRUD de vozes, clipe canônico + `example_text`, player no modal, card
  "Modelos em memória" do dashboard (port do HardwareStatus com as lições de
  match por command line). *Aceite: criar/editar/transcrever voz local.*
- [ ] **S4.2 — Voz a partir de clipe + voice design** (0,5–1 sem)
  menu de contexto da timeline (3–60s), frame do playhead como avatar,
  clonagem/desing (OmniVoice/Fish). *Aceite: criar voz a partir de clipe.*
- [ ] **S4.3 — Import Fish/ElevenLabs** (0,5 sem)
  amostra→clipe canônico com whitelist de hosts **incluindo o bucket R2 da
  Fish** (lição 1561f55). *Aceite: importar voz de cada provedor.*
- [ ] **S4.4 — Google Drive backup** (0,5–1 sem) — GUIA §6
  OAuth loopback no Tauri (deep link), upload dos arquivos do perfil.
  *Aceite: backup/restauração no Drive.*

## S5 — Distribuição (2–3 semanas)

**Objetivo:** instalador nas 3 plataformas + dados do app atual migráveis.

- [ ] **S5.1 — Bundlers** (1 sem) — GUIA §7
  NSIS Windows (reusar licenças/kill-app/limpeza do legado), DMG macOS,
  AppImage/deb Linux; recursos por plataforma (python-runtime, ffmpeg).
  *Aceite: instalador Windows limpo instalando e rodando.*
- [ ] **S5.2 — Updater + assinatura** (0,5 sem) — GUIA §7
  `tauri-plugin-updater`; assinatura Windows (Azure Trusted Signing) e
  notarização macOS (decidir custo das contas com o dono — sem assinatura o
  macOS avisa no Gatekeeper). *Aceite: update E2E entre 2 builds de teste.*
- [ ] **S5.3 — Instalação de engines sob demanda** (0,5–1 sem)
  mesmos instaladores por botão (Drama-3/S1 manual, demais automáticos),
  slots de status, progresso — port da UX atual. *Aceite: instalar Drama-3
  pelo app novo.*
- [ ] **S5.4 — Import de dados do app atual** (0,5–1 sem) — REGRAS R4
  SQLite + `storage/` do NativePHP → perfil novo, com validação de schema e
  cópia de segurança prévia. *Aceite: máquina do dono migra com projetos e
  vozes intactos.*

## S6 — Cutover (1–2 semanas)

**Objetivo:** trocar oficialmente, sem apagar a retaguarda.

- [ ] **S6.1 — Paridade guiada por testes** — checklist completo do inventário
  (123 rotas × commands; 12 jobs × fila; telas × fluxos). *Aceite: 100%.*
- [ ] **S6.2 — Dupla operação final** — usar o app novo no fluxo real do dono
  por 1 semana; bugs de paridade viram hotfixes. *Aceite: sem bloqueios.*
- [ ] **S6.3 — Promoção** — branch da migração vira main; PHP/Composer
  removidos do pacote; docs atualizadas (`BUILD_DESKTOP.md`,
  `DOCUMENTACAO_TECNICA.md`, READMEs); release **1.0**. Web de dev
  (deve.fishdub.com.br) passa a servir apenas se o dono quiser manter o modo
  web legado — decisão na hora.

---

## Resumo de dependências

```
S0 ──► S1 ──► S2 ──► S3 ──► S4 ──► S5 ──► S6
        └──────────────▲─────────────┘
          S2 e S3 podem alternar; S4 exige S3; S5 exige S4 (import precisa
          dos dados todos existindo no schema novo); S6 exige S5.
```

## Estimativa total: ~17–25 semanas
