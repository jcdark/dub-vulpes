# Estudo de Migração de Linguagem — Dub Vulpes desktop multiplataforma

> **Pedido do dono (31/10/2026):** "O número de problemas que tem dado no
> sistema do Dub Vulpes é grande; verifique uma linguagem de programação que
> seja desktop, compatível Windows, Linux e Mac, que preserve todas as
> funcionalidades existentes hoje, para estudarmos uma migração" — com plano
> em sprints e vantagens/desvantagens.
>
> **Decisão do dono (31/10/2026):** **Electron/Node está fora** ("não quero
> mais Electron/Node"). O alvo recomendado passou a ser **Tauri + Rust** —
> linguagem desktop de verdade, reaproveitando a UI React existente.
>
> **Documentos-irmãos:** `ANALISE_DESKTOP.md` (estratégias de empacotamento),
> `MIGRACAO_FULL_TS.md` (**SUPERADO** pela decisão de 31/10/2026 — mantido
> como referência histórica; o inventário de §2 e as lições de execução
> continuam válidos).
> **PLANO DE EXECUÇÃO:** `MIGRACAO_TAURI/` (README + REGRAS + PLANO + GUIA) —
> é por lá que a migração corre, uma etapa por sessão.

---

## 1. Diagnóstico: de onde vêm os problemas

A instabilidade recorrente se concentra na **camada PHP do runtime desktop**,
não no produto em si:

| Sintoma recente | Causa raiz (camada PHP/Laravel) |
|---|---|
| Worker de fila executa código velho após mudança | `queue:work` é processo long-running que não relê código |
| 500 no login apontando para banco de outro sistema | Cache de config gerado por ferramenta externa vence o `.env` |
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

| # | Opção | Reusa a UI React? | Linguagem do núcleo | Binário | RAM idle | Veredito |
|---|---|---|---|---|---|---|
| A | Electron + TypeScript | ✅ 100% | TS (Node) | ~150–250 MB | ~150–400 MB | ❌ **Rejeitada pelo dono** |
| B | **Tauri 2 + Rust** | ✅ 100% | **Rust** | ~10–30 MB | ~40–80 MB | ⭐ **Recomendada** |
| C | Wails v3 + Go | ✅ 100% | Go | ~10–30 MB | Baixa | Alternativa (v3 estável só desde 26/10/2026) |
| D | Avalonia + C# (.NET) | ❌ UI em XAML | C# | ~80–150 MB | Média | "100% nativa" — custo de reescrita total |
| E | Flutter (Dart) | ❌ UI em Dart | Dart | ~50–100 MB | Média | Ídem; mídia/vídeo fraca |
| F | Compose Multiplatform (Kotlin) | ❌ UI em Compose | Kotlin | ~100 MB+ (JVM) | Alta | Ídem |
| G | Qt 6 (C++/PySide) | ❌ UI em QML/Widgets | C++ | Médio | Baixa | Ídem; licença GPL/comercial |
| H | Ficar no NativePHP (baseline) | ✅ | PHP | ~214 MB | Alta | Mantém todas as causas-raiz do §1 |

**Nota crítica para um editor de DUBLAGEM (vídeo):** Tauri e Wails usam o
WebView do SO (WebView2 no Windows, WKWebView no macOS, WebKitGTK no Linux).
No **Linux** o WebKitGTK tem histórico de lacunas de codecs (H.264/AAC) — para
exportação/preview de vídeo, o plano mitiga com ffmpeg (preview por pipeline
próprio em vez de depender do decodificador do WebView) e validação de codec
no Sprint 0 **antes** de comprometer o resto.

## 3. Vantagens e desvantagens

### B — Tauri + Rust ⭐ RECOMENDADA

✔ **Vantagens**
- **Linguagem desktop de verdade** (compilada, sem GC, sem runtime embutido)
  — e elimina o PHP e TODA a classe de problemas da tabela do §1.
- UI React/i18n/tema **100% reaproveitados** — o que preserva as
  funcionalidades no prazo; o que migra é a orquestração (Rust).
- Binário ~10–30 MB e RAM mínima (usa o WebView do SO; sem Chromium embutido).
- Núcleo robusto para exatamente as necessidades do app: `tokio` (fila
  in-process async), `rusqlite`/`sqlx` (SQLite + migrations), `reqwest`
  (sidecars/Fish/ElevenLabs), `tauri-plugin-shell` (spawn/monitor de
  sidecars), `tauri-plugin-updater` (auto-update), bundler NSIS/MSI/DMG/AppImage.
- Compilador rigoroso: classes inteiras de bug de runtime somem; refactors
  seguros — bom par com desenvolvimento assistido por IA.

✖ **Desvantagens**
- **Curva de aprendizado Rust** (ownership, lifetimes, async) — a execução é
  mais lenta que TS, refletida na estimativa dos sprints.
- WebView diverge por SO — o caso de vídeo no Linux exige mitigação (§2).
- Ecossistema de mídia menor que o de Node; debugging Rust mais duro.
- IPC por commands com contratos tipados (serde/zod) exige disciplina.

### C — Wails v3 + Go (alternativa webview)

✔ Go é simples e produtivo; binário pequeno.
✖ v3 estável há dias (26/10/2026) — API nova, comunidade menor, menos
  referências em apps de mídia; mesmos riscos de WebView do Tauri.

### D/E/F/G — Reescrita total de UI (Avalonia/Flutter/Compose/Qt)

✔ App 100% nativo em linguagem desktop clássica; sem WebView.
✖ **Reescrever Editor + Timeline + 82 componentes destrói o principal ativo do
  projeto** — 12–24 meses para um dev solo, com regressão garantida em
  funcionalidades sutis. Só faz sentido se um dia a UI for descartada por
  decisão de produto — não para preservar funcionalidades.

### H — Baseline NativePHP

✔ Zero esforço; produto funcionando hoje.
✖ Mantém todas as causas-raiz do §1; cada correção é paliativo.

## 4. Recomendação

**Tauri 2 + Rust** — atende ao pedido literal (linguagem desktop, Win/Linux/
macOS) preservando a UI React e os 5 sidecars Python; eliminando PHP **e**
Node/Electron do pacote. Wails+Go é o plano B se Rust se mostrar um peso
demais na execução (a arquitetura dos sprints é a mesma).

## 5. Plano em sprints (1 dev · ~17–25 semanas)

Inspirado nas fases F0–F6 do plano superado, reestimado para Rust. Regra de
execução: **1 sprint por sessão**; os 209 testes PHPUnit são a ESPECIFICAÇÃO —
cada sprint porta os testes do seu domínio antes de fechar; commit por sprint;
o app NativePHP continua sendo o produto de referência até o S6.

| Sprint | Escopo | Entregável / aceite | Estimativa |
|---|---|---|---|
| **S0** | Scaffold Tauri 2 + Vite + React (renderer atual migrado); núcleo Rust: commands por domínio (serde), SQLite (`rusqlite`) + port 1:1 das 44 migrations, segredos (keyring/safeStorage), logging em arquivo, i18n; **prova de vídeo/áudio no WebView dos 3 SOs** | Shell abre, banco migrado, smoke de commands; POC de codec documentada | 3–4 sem |
| **S1** | Domínio + CRUD: repositórios Rust (projects, chapters, tracks/clips, generations, vozes, emotions, books, users) + telas básicas no cliente invoke | Gestão completa de projetos sem PHP; testes de repositório | 3–4 sem |
| **S2** | Pipeline de mídia: ffmpeg/ffprobe via `tokio::process`, custom protocol com Range, fila in-process persistida (progresso por evento), exports/mixdown/stems | Importar vídeo, gerar/exportar/mixar sem PHP; testes dos jobs com fixtures | 3–4 sem |
| **S3** | Orquestração de IA: supervisor dos sidecars (spawn/health/restart, gpu-policy), step planner, geração TTS/STS/transcrição, clientes Fish/ElevenLabs + BYOK | Pipeline completo de dublagem com sidecars reais; testes com sidecars fake | 3–4 sem |
| **S4** | Vozes + backup: biblioteca de referência, voice design/clonagem, import Fish/ElevenLabs, emotions/descriptores, Google Drive (OAuth loopback) | Ecossistema de vozes em paridade | 2–3 sem |
| **S5** | Distribuição: bundler NSIS/MSI + DMG/AppImage, updater, assinatura, **importação dos dados do app atual** (SQLite + storage) | Instalador 1.0-alpha; instalação limpa e sobre app atual com dados | 2–3 sem |
| **S6** | Cutover: checklist de paridade guiado pelos 209 testes, remoção total do PHP, docs | Checklist 100% + testes portados verdes; release 1.0 | 1–2 sem |
| **S7** (opt.) | Reavaliar Wails/Go **se** Rust se mostrar impeditivo (arquitetura preservada) | Decisão documentada | — |

**Ficam de fora (não fazer):** servidores/multiusuário, novos motores de IA,
refactor visual da UI, Pinokio (a decisão de 04/10 — "só pós-migração" —
precisa ser reavaliada pelo dono, pois o plano que a ancorava foi superado).

## 6. Riscos e mitigações

| Risco | Mitigação |
|---|---|
| Big-bang / branch eterno | Sprints independentes, cada um termina utilizável; commit por sprint |
| Regressão silenciosa | 209 testes = especificação; port por domínio ANTES de fechar o sprint |
| Curva Rust desacelerar | Sprints reestimados (§5); plano B Wails/Go sem mudança de arquitetura |
| Vídeo no WebView do Linux | POC de codec no S0; preview/exports via ffmpeg (não do WebView) |
| Dados dos usuários | Schema idêntico + ferramenta de import no S5; A/B até o cutover |
| Comportamento implícito do Eloquent | Port 1:1 das queries; nada de "melhorar no meio" |
| Scope creep | Refactor de UI PROIBIDO durante a migração |
