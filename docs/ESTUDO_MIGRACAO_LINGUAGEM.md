# Estudo de Migração de Linguagem — Dub Vulpes desktop multiplataforma

> **Pedido do dono (31/10/2026):** "O número de problemas que tem dado no
> sistema do Dub Vulpes é grande; verifique uma linguagem de programação que
> seja desktop, compatível Windows, Linux e Mac, que preserve todas as
> funcionalidades existentes hoje, para estudarmos uma migração" — com plano
> em sprints e vantagens/desvantagens.
>
> **Documentos-irmãos:** `MIGRACAO_FULL_TS.md` (plano de execução Electron+TS,
> fases F0–F6), `ANALISE_DESKTOP.md` (estratégias de empacotamento A–E).
> Este documento **compara linguagens/plataformas** e recomenda um alvo; a
> execução detalhada continua sendo a do `MIGRACAO_FULL_TS.md`.

---

## 1. Diagnóstico: de onde vêm os problemas

A instabilidade recorrente se concentra na **camada PHP do runtime desktop**,
não no produto em si:

| Sintoma recente | Causa raiz (camada PHP/Laravel) |
|---|---|
| Worker de fila executa código velho após deploy | `queue:work` é processo long-running que não relê código |
| 500 no login com banco errado (`mantis_ensaio`) | Cache de config gerado por ferramenta externa vence o `.env` |
| "Acesso negado" em rename de views compiladas | Dois runtimes PHP (Apache + CLI) brigando pelos mesmos arquivos |
| Tela preta no site | Artefato de dev (`public/hot`) virou estado de produção |
| Instalador ~214 MB, boot lento | Runtime PHP + Laravel + Electron embutidos |

O que **não** é PHP: a inferência de IA já vive em 5 sidecars HTTP Python/C++
(ai-runner :8765, Fish Speech :8086/:8087, Seed-VC :8766, OmniVoice :8767,
Drama-3/audiocpp :8768) — **em qualquer migração eles permanecem como estão**.
O que migra é a camada de orquestração (94 classes, 116 rotas, 10 jobs,
44 migrations, fila, storage, supervisor de sidecars) e a UI continua React.

**Critério de filtro dos candidatos:** preservar TODAS as funcionalidades em
prazo realista ⇒ obrigatoriamente **reaproveitar o React existente** (82
arquivos; `Editor.tsx` 1,7k linhas; `Timeline.tsx` 1,1k). Opções que exigem
reescrita de UI são inviáveis para um desenvolvedor solo.

## 2. Candidatos avaliados (estado 2026)

| # | Opção | Reusa a UI React? | Linguagem do núcleo | Binário | RAM idle | Maturidade |
|---|---|---|---|---|---|---|
| A | **Electron + TypeScript** | ✅ 100% | TS (Node) | ~150–250 MB | ~150–400 MB | Altíssima |
| B | **Tauri 2/3 + Rust** | ✅ 100% | Rust | ~10–30 MB | ~40–80 MB | Alta (v2 estável) |
| C | **Wails v3 + Go** | ✅ 100% | Go | ~10–30 MB | Baixa | v3.0.0 estável desde 26/10/2026 (recém) |
| D | Avalonia + C# (.NET) | ❌ UI em XAML | C# | ~80–150 MB | Média | Alta (Linux com caveats) |
| E | Flutter (Dart) | ❌ UI em Dart | Dart | ~50–100 MB | Média | Desktop estável; mídia/vídeo fraca |
| F | Compose Multiplatform (Kotlin) | ❌ UI em Compose | Kotlin | ~100 MB+ (JVM) | Alta | Média |
| G | Qt 6 (C++/PySide) | ❌ UI em QML/Widgets | C++ | Médio | Baixa | Alta; licença GPL/comercial |
| H | Ficar no NativePHP (baseline) | ✅ | PHP | ~214 MB | Alta | É o status quo atual |

**Nota crítica para um editor de DUBLAGEM (vídeo):** Electron embute Chromium
→ comportamento de `<video>`, decodificadores (H.264/AAC) e Web Audio
**idêntico nos 3 SOs**. Tauri/Wails usam o WebView do SO: no **Linux**
(WebKitGTK) há histórico de lacunas de codecs/licenciamento — risco real de
comportamento divergente de vídeo/áudio por sistema.

## 3. Vantagens e desvantagens (top 3)

### A — Electron + TypeScript ⭐ RECOMENDADA

✔ **Vantagens**
- Única peça reescrita é a orquestração; UI/i18n/tema 100% reaproveitados.
- Um único runtime JS no pacote — elimina o PHP e TODA a classe de problemas
  da tabela do §1 (worker velho, cache de config, conflito de runtimes, `hot`).
- Chromium embutido: vídeo/áudio idêntico nos 3 SOs (crítico no editor).
- Ecossistema gigante para exatamente o que o app precisa (ffmpeg wrappers,
  better-sqlite3, electron-updater, zod, TanStack Query).
- Plano F0–F6 já existe, com inventário e decisões fechadas (D1–D7) — o
  custo desta migração já está estimado em 15–22 semanas.
- Reaproveita o shell atual do `nativephp/electron` (splash, kill-app, NSIS).

✖ **Desvantagens**
- Binário grande e RAM mais alta (Chromium embutido).
- Precisa disciplinar a fila própria in-process (o Laravel fazia isso).
- Código de main process assíncrono/IPC exige rigor (zod nos contratos).

### B — Tauri + Rust

✔ Binário ~20–50× menor, RAM bem menor, startup rápido, segurança forte,
  auto-update e bundler multiplataforma nativos.
✖ **Rust tem curva de aprendizado íngreme** (borrow checker, async) — custo
  alto em dev solo; WebView do SO = divergência de vídeo/áudio por SO
  (WebKitGTK no Linux); ecossistema de mídia menor; reescrita da orquestração
  em Rust é mais lenta que em TS; perde-se o reaproveitamento do shell atual.

### C — Wails v3 + Go

✔ Go é simples e produtivo; binário pequeno; v3 ficou estável agora
  (26/10/2026) — API nova, comunidade menor.
✖ Mesmos riscos de WebView do Tauri; ecossistema de áudio/vídeo/banco fraco
  comparado a Node; v3 recém-nascida (bugs de borda esperados); menos
  referências de apps de mídia em produção.

### D–G — Reescrita de UI (Avalonia/Flutter/Compose/Qt)

✔ Performance nativa e binários enxutos (D/E), apelo "app de verdade".
✖ **Reescrever Editor + Timeline + 82 componentes destrói o principal ativo do
  projeto** — esforço de 1–2 anos para um dev solo, com regressão garantida em
  funcionalidades sutis (timeline, waveforms, export). Descartadas.

### H — Baseline NativePHP

✔ Zero esforço; produto funcionando hoje.
✖ Mantém todas as causas-raiz do §1; cada correção é paliativo.

## 4. Recomendação

**Electron + TypeScript**, evoluindo o plano já fechado em
`MIGRACAO_FULL_TS.md` (decisão D1 lá registrada é **reafirmada** por este
estudo, agora com o diagnóstico de instabilidade como motivação adicional).
Tauri+Rust permanece a alternativa **se** tamanho de binário/RAM virar
exigência de produto **depois** do cutover — migrar de Electron para Tauri
nessa altura é barato (a UI React é a mesma).

## 5. Plano em sprints (1 dev · ~15–22 semanas)

Mesmas fases do `MIGRACAO_FULL_TS.md` com numeração de sprint e critérios de
aceite. Regra de execução: **1 sprint por sessão**, testes do domínio portados
antes de fechar o sprint, commit por sprint, app NativePHP continua sendo o
produto de referência até o S7.

| Sprint | Escopo | Entregável / aceite | Estimativa |
|---|---|---|---|
| **S0** | Scaffold Electron+Vite+TS sobre o shell atual; IPC tipado (zod); SQLite (better-sqlite3) + port 1:1 das 44 migrations; safeStorage; logging; i18n | Shell abre, banco migrado, smoke de IPC; vitest de schema idêntico | 2–3 sem |
| **S1** | Domínio + CRUD: repositórios TS (projects, chapters, tracks/clips, generations, vozes, emotions, books, users) + telas básicas no cliente IPC | Gestão completa de projetos sem PHP; vitest de repositórios | 3–4 sem |
| **S2** | Pipeline de mídia: ffmpeg/ffprobe, imports por file picker, streaming `protocol://` com Range, fila in-process com progresso por IPC push, exports/mixdown/stems | Importar vídeo, gerar/exportar/mixar sem PHP; vitest dos jobs com fixtures | 3–4 sem |
| **S3** | Orquestração de IA: supervisor dos sidecars (port do LocalServerSupervisor/EngineResidency/gpu-policy), GenerationStepPlanner, geração TTS/STS/transcrição, BYOK | Pipeline completo de dublagem com sidecars reais; vitest com sidecars fake | 2–3 sem |
| **S4** | Vozes + backup: biblioteca de referência, voice design/clonagem, import Fish/ElevenLabs, emotions/descriptores, Google Drive | Ecossistema de vozes em paridade; vitest padrão ReferenceVoiceTest | 2–3 sem |
| **S5** | Shell + distribuição: NSIS (licenças/kill-app reaproveitados), auto-update, assinatura, **ferramenta de importação de dados do app atual** | Instalador 1.0-alpha; instalação limpa e sobre app atual com dados | 2–3 sem |
| **S6** | Cutover: checklist de paridade guiado pelos 209 testes, remoção total do PHP, docs | Checklist 100% + testes portados verdes; release 1.0 | 1–2 sem |
| **S7** (opt.) | Avaliação Tauri/Rust pós-cutover **se** binário/RAM virar dor de produto | Decisão documentada (migra barata — UI é a mesma) | 1–2 sem |

**Ficam de fora (não fazer):** servidores/multiusuário, novos motores de IA,
refactor visual da UI, Pinokio (só pós-cutover, decisão do dono de 04/10).

## 6. Riscos e mitigações

Herdados do §5 do `MIGRACAO_FULL_TS.md`: big-bang (mitigado por sprints
independentes), regressão silenciosa (209 testes como especificação), dados de
usuários (schema idêntico + import no S5), scope creep (refactor de UI
proibido durante a migração), motivação (S0–S2 já entregam valor isolado).
