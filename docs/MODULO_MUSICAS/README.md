# Módulo de Dublagem de Músicas (covers) — Dub Vulpes

> Criado em 18/11/2026 a partir do pedido do dono: trazer para dentro do Dub
> Vulpes a MESMA ferramenta usada no skill `/cover` (YuE2 via ComfyUI +
> Demucs/Whisper), como um módulo de "dublagens de músicas" irmão dos
> capítulos, vinculado a projetos. Decisões fechadas com o dono:
> **motor = só YuE2** (ComfyUI headless porta 8189) e **partitura em texto
> ABC com edição apenas das letras** (notas ficam read-only).
>
> Revisado em 19/11/2026 com 4 decisões novas do dono: **(1) fluxo adicional
> "voz do sistema canta"** — o vocal extraído pelo Demucs é convertido para
> uma voz CLONADA do próprio app pelo STS existente e mixado de volta com o
> instrumental (etapa S7); **(2) bootstrap guiado de modelos** — botão em
> Configurações → Engines baixa YuE2/SheetSage2 do Hugging Face quando não
> existem (padrão Drama-3, etapa S0.5); **(3) GPU policy-aware com fallback
> automático** — ComfyUI/Demucs/Whisper respeitam a placa principal do
> `gpu-policy.json` e caem para a placa de apoio quando ela está cheia (sai
> o fixo "GPU 1 / GPU 0" do skill); **(4) motores organizados por CATEGORIA
> nas Configurações → Engines** (TTS · STS/timbre · Sing/música) — a
> categoria Sing nasce só com o YuE2, mas já preparada para receber o
> ACE-Step como segunda opção selecionável quando o dono aprovar.

## Documentos desta pasta

| Documento | O que é |
|---|---|
| [REGRAS.md](REGRAS.md) | **Constituição** do módulo: princípios, proibições, regras de GPU/áudio/banco, convenções herdadas do skill `/cover`. Ler antes de qualquer etapa (2 min) |
| [PLANO.md](PLANO.md) | **Etapas** S0–S7 (inclui S0.5 bootstrap e S7 voz do sistema) com escopo por camada, tarefas, critérios de aceite e estimativas |
| [GUIA.md](GUIA.md) | **Guia técnico**: integração ComfyUI/YuE2, os 10 nodes do workflow, extração vocal, formato ABC, schema do banco, máquina de estados dos jobs, storage, config, bootstrap de modelos e gestão de GPU |
| [VOZES.md](VOZES.md) | **Material de vozes**: como o YuE2 define voz, o Caminho C (voz do sistema canta — no escopo), alternativas futuras (ACE-Step, DiffSinger/OpenUtau), onde achar mais vozes e como criar vozes novas |

## Resumo executivo (1 parágrafo)

Adicionar ao Dub Vulpes um módulo **"Músicas"** (irmão dos capítulos, filho de
projeto): upload do áudio original → pergunta "extrair vocal?" (Demucs
htdemucs two-stems, modo novo do `audio-split.py` já embutido) → grade de
letra **Romaji \| pt-BR** (uma linha por verso, com tags de seção) → painel de
parâmetros de geração → partitura **ABC** extraída do áudio (SheetSage2),
visualizável em texto com só as letras editáveis e exportável em `.abc` →
**coluna de resultados à direita** com um áudio por geração (player,
renomear, excluir, favoritar). **Duas rotas de geração no mesmo estúdio:**
**YuE2** (letra + melodia de referência → cover cantado com timbre amostrado
pelo modelo, controlado por style + seed) e **voz do sistema** (o vocal
extraído pelo Demucs é convertido para uma voz clonada do próprio app pelo
STS existente e mixado de volta com o instrumental). Backend segue os
padrões do app (fila no banco + job com `status/stage/steps` + polling
`/status`), o armazenamento fica em
`storage/app/public/projects/{p}/songs/{s}/…` servido por `/storage/`, e a
instalação dos modelos do YuE2 é guiada pela tela de engines (download do
Hugging Face com progresso, padrão Drama-3).

## Como executar

Abra a sessão com: **"Execute a etapa S⟨n⟩ de `docs/MODULO_MUSICAS/PLANO.md`"**.
Uma etapa por sessão, na ordem; leia REGRAS.md antes de começar e o capítulo
correspondente do GUIA.md. Marque as caixas do PLANO.md ao concluir e
registre o commit da etapa.

## Notas de uso (implementação concluída em 19/11/2026)

Todas as etapas S0–S7 foram implementadas (backend + front + testes). Como o
dono opera o módulo no dia a dia:

1. **Uma vez (bootstrap)**: Configurações → Engines → seção **Sing
   (música/canto)** → card **YuE2** → botão "Instalar modelos" baixa os ~5 GB
   do Hugging Face (o ComfyUI em si já deve estar instalado — o passo falha
   com instrução quando não está).
2. **Criar a canção**: tela do projeto → "Nova canção" (ou menu Músicas →
   "Nova canção" escolhendo o projeto). O estúdio abre com 4 regiões.
3. **Áudio**: envie o mp3/flac/wav do original; o app pergunta "Extrair o
   vocal?" — sim roda o Demucs (na placa da policy) e depois o vocal pode
   ser marcado como áudio ativo. Áudio > 6 min pede confirmação.
4. **Grade de letra**: uma linha por verso — Romaji (original) | pt-BR
   (produção), tag de seção por linha, `/` na coluna pt-BR = quebra de
   linha real. Salvar com o botão (ou autosave de 30 s). "Preview do txt"
   mostra exatamente o texto que entra no YuE2.
5. **Gerar cover (YuE2)**: painel Configurações → aba YuE2 → style (com
   presets OP energico/Balada emocional), seed (base 20261121; "Manter
   última seed" repete a rodada), knobs com defaults vencedores → "Gerar".
   O modal mostra as etapas (ejeção → VRAM → submit → geração → mp3) e o
   resultado entra na coluna direita (tocar/favoritar/excluir/download).
   Opcional: gerar a partitura antes e marcar "Usar partitura na geração".
6. **Partitura**: região "Partitura ABC" → "Gerar partitura do áudio
   ativo" (SheetSage2) → editor com notas read-only e só as linhas `w:`
   (letra) editáveis → "Exportar .abc".
7. **Voz do sistema canta**: aba "Voz do sistema" no painel → escolha a voz
   (sistema ou referência) + motor STS + knobs + volumes do mix → "Cantar
   com voz do sistema". Stems ausentes são extraídos antes pelo job; o
   resultado entra na MESMA coluna, com badge de semelhança quando medido.
8. **GPU**: a placa do ComfyUI segue a GPU principal escolhida em
   Configurações → Hardware (o card Sing mostra a placa em uso); com a
   principal cheia, a geração re-sobe automaticamente na placa de apoio.
   Extração/geração/conversão nunca rodam em paralelo (trava do módulo).
9. **Manutenção**: reinicie `php artisan queue:work` após atualizar jobs.

