# REGRAS — Migração Tauri + Rust (constituição)

> Vale para TODA sessão que executar a migração. Se uma regra impedir um
> avanço legítimo, discuta com o dono e registre a exceção aqui — nunca
> contorne em silêncio.

## R1 — Projeto novo standalone; o produto em operação é intocável

- **[31/10/2026 — decisões do dono]** A reescrita acontece em **projeto NOVO
  "Vulpes Desktop", em `C:\wamp64\www\vulpes-desktop`** (repo próprio, commit
  inicial 558100f, com AGENTS.md + HANDOFF + docs de migração já transferidos
  e adaptados). **A execução da migração acontece NO PROJETO NOVO** (sessão
  aberta na pasta dele) — nesta árvore (fishDub) nada da migração roda.
- O fishDub **continua servindo** (`deve.fishdub.com.br` via Apache) e é a
  referência de comportamento e o produto em operação até o cutover. O papel
  do fishDub na migração é **read-only**: o projeto novo LERÁ o código para
  portar (UI, migrations, sidecars) — nada aqui é modificado por conta de
  uma etapa da migração (bug encontrado = trabalho normal do fishDub, à parte).
- Releases do app atual continuam normalmente durante toda a migração
  (correções de bug e melhorias de produto não param).

## R2 — Paridade antes de melhoria

- A migração **preserva funcionalidades, não introduz features**. Cada command
  Rust deve reproduzir o comportamento do equivalente PHP **inclusive nos
  detalhes** (mensagens de erro, formatos, caminhos, nomes de campo JSON).
- **PROIBIDO durante a migração**: refactor visual da UI, novas features,
  novos motores de IA, mudança de schema de banco (além do port 1:1),
  "melhorias" de arquitetura fora do GUIA.md.
- Qualquer melhoria anotada no caminho vai para `BACKLOG-POS-CUTOVER` (lista
  no fim deste arquivo) e é executada depois do S6.

## R3 — Testes são a especificação

- Os **264 testes** do app atual (48 arquivos PHPUnit) são o contrato de
  comportamento. Cada etapa porta os testes do seu domínio **antes** de ser
  dada por concluída (repositórios → `#[cfg(test)]` Rust com SQLite
  in-memory; renderer → vitest com mocks de `invoke`).
- Sem testes portados verdes, a etapa não está pronta (ver R8).

## R4 — Dados do usuário

- Schema SQLite portado **1:1** das 45 migrations (mesmas tabelas, colunas,
  índices, `user_version`). Nada de "aproveitar e normalizar".
- A ferramenta de import (S5) lê o banco + `storage/` do app atual e valida
  schema antes de copiar. **Nunca** testar import contra os dados reais do
  dono sem cópia de segurança prévia.

## R5 — Sidecars são imutáveis nesta migração

- Os 5 sidecars (ai-runner :8765, Fish Speech :8086/:8087, Seed-VC :8766,
  OmniVoice :8767, audiocpp/Drama-3 :8768) e o `audio-split.py` **não mudam**:
  mesmos contratos HTTP, mesmos diretórios de engines, mesmo `gpu-policy.json`.
  O supervisor Rust apenas spawn/monitora (ver GUIA.md §5).
- Exceção permitida: correção de bug real no sidecar, tratada no repo como
  hoje (commit próprio, fora do escopo da etapa).

## R6 — Ritmo de execução

- **Uma etapa por sessão** (`"Execute a etapa S⟨n⟩.⟨m⟩ do PLANO.md"`); não
  iniciar a seguinte sem o aceite da anterior marcado no PLANO.md.
- Commit por etapa, mensagem `migr(tauri): S⟨n⟩.⟨m⟩ — ⟨título⟩`.
- A migração pode pausar entre etapas sem prejuízo: cada etapa termina
  utilizável (nada de branch eterno / big-bang).

## R7 — Segurança e UI (herdadas do AGENTS.md, agora no novo projeto)

- Token do Hugging Face: regras do AGENTS.md continuam valendo (não tratar
  como urgência, não sugerir remoção — a menos que o dono pergunte).
- **Nenhum diálogo nativo do JS** (`window.alert/confirm/prompt`) no renderer
  — no projeto novo, os equivalentes `appAlert`/`appConfirm` do design system
  são portados **junto com os primeiros componentes** (S0) para a regra valer
  desde o primeiro dia.
- Segredos (BYOK Fish/ElevenLabs, HF token) via `keyring`/DPAPI no S0 —
  nunca em texto plano, nunca no pacote.

## R8 — Definição de Pronto (por etapa)

Uma etapa está PRONTA quando: (1) código implementado; (2) testes do domínio
portados e verdes; (3) smoke manual feito na máquina do dono (Windows —
macOS/Linux entram nas etapas de build S5/S6 via CI); (4) PLANO.md atualizado
(caixa marcada + commit + data); (5) desvios/decisões registrados no GUIA.md
§8 (ADRs leves).

## R9 — Fronteira Rust × TypeScript

- **Rust**: banco, fila, arquivos, ffmpeg, sidecars, HTTP externo, segredos —
  tudo que é estado/processo/dado.
- **TS (renderer)**: só apresentação e chamadas `invoke`. Nada de Node
  (não existe Node no Tauri), nada de acesso direto a fs/net do renderer além
  do custom protocol de mídia.
- Contratos dos commands: JSON `snake_case` com os **mesmos nomes de campo**
  que os handlers PHP usam hoje (o front muda o mínimo: de `route('x')` +
  Inertia para `invoke('x')` + TanStack Query).

## R10 — Rollback

O app atual permanece instalável/operável durante toda a migração; qualquer
etapa pode ser abandonada sem custo para o produto. O cutover (S6) só ocorre
com aprovação explícita do dono.

---

## BACKLOG-POS-CUTOVER (anotações de "depois")

- Reavaliar distribuição via Pinokio (decisão de 04/10 ficou sem âncora com a
  rejeição do Node — o dono decide quando o assunto voltar).
- Avaliar Tauri mobile (iOS/Android) se surgir demanda de app de revisão.
- Quantizações maiores do Drama-3 (Q4/Q5) se GPU nova comportar.
