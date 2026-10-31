# Migração Tauri + Rust — Dub Vulpes desktop

> **Criada em 31/10/2026** a partir da decisão do dono ("não quero mais
> Electron/Node; preciso de uma linguagem desktop") e do estudo
> `../ESTUDO_MIGRACAO_LINGUAGEM.md`. Fundamento técnico do alvo:
> **Tauri 2 + Rust**, UI **React existente** reaproveitada, **5 sidecars de IA
> intocados**.

## Documentos desta pasta

| Documento | O que é |
|---|---|
| [REGRAS.md](REGRAS.md) | **Constituição** da migração: princípios, proibições, definição de pronto. Vale para toda sessão que executar a migração |
| [PLANO.md](PLANO.md) | **Etapas** S0–S6 com escopo, tarefas, critérios de aceite e estimativas |
| [GUIA.md](GUIA.md) | **Guia técnico**: arquitetura alvo, árvore de diretórios, mapeamento Laravel→Rust, ferramentas, padrões de código e de teste, distribuição, import de dados |

## Resumo executivo (1 parágrafo)

Substituir a camada PHP/Laravel (orquestração: 123 rotas, 12 jobs, 45
migrations, fila, storage, supervisor de sidecars) por um **núcleo Rust no
Tauri 2**, mantendo a UI React (63 módulos TS/TSX) e os sidecars Python/C++
exatamente como estão — em **checkout separado**, por sprints (S0–S6,
~17–25 semanas), com os 264 testes atuais como especificação de paridade, o
app NativePHP operando normalmente até o cutover (S6) e importação dos dados
do usuário na S5.

## Como executar

Abra a sessão com: **"Execute a etapa S⟨n⟩.⟨m⟩ de `docs/MIGRACAO_TAURI/PLANO.md`"**.
Uma etapa por sessão, na ordem; leia REGRAS.md antes de começar (2 min) e o
capítulo correspondente do GUIA.md. Marque as caixas do PLANO.md ao concluir
e registre o commit da etapa.
