# VOZES — Material de análise: vozes cantadas no módulo de músicas

> Documento de apoio ao dono (18/11/2026; atualizado em 19/11/2026): como a
> voz cantada funciona na ferramenta escolhida (YuE2), o que o app vai
> oferecer, e os caminhos existentes no ecossistema para **vozes nomeadas**.
> **O Caminho C (voz do sistema canta — STS sobre stem) ENTROU no escopo em
> 19/11/2026** (etapa S7 do [PLANO.md](PLANO.md)); ACE-Step e DiffSinger
> seguem como material de decisão futura.

## 1. Como o YuE2 define a voz (situação atual)

- **Não existe seleção de voz/singer no YuE2.** Não há arquivos de voz
  (`.pt`/`.ckpt`), nem parâmetro de singer, nem mecanismo de clonagem de
  timbre no fluxo local. O timbre cantado é **amostrado do próprio modelo 3B**.
- O controle que existe é o **prompt `style`** (texto em inglês) + a **seed**:
  - `style` define o personagem da voz: `"powerful anime opening, pop rock"`,
    `"melancholic j-rock anime opening, high-pitched raspy male tenor vocals,
    strained emotional singing, mid-tempo alternative rock band"`,
    `"gentle emotional female vocals, soft orchestral anime ending ballad"`
    (exemplos reais usados/aprovados pelo dono).
  - A **seed fixa por projeto** (convenção 20261121, consecutivas para N
    versões) é o que dá comparabilidade entre rodadas; mudar a seed muda o
    fraseado e variações do timbre.
- O fraseado (sílaba→nota) também é amostrado na geração — parte da
  "personalidade" da voz vem daí.
- **Consequência prática:** a "voz" de uma canção no módulo = par
  (`style`, `seed`) + letra. É isso que o app salva e reusa.

### YuE2 CANTA — não faz diálogo falado (esclarecimento ao dono, 19/11/2026)

O YuE2 é um modelo **text-to-SONG**: a saída dele é **sempre cantada**. O
fluxo cover (letra + melodia ABC extraída pelo SheetSage2) espera **MÚSICA**
— sobre um diálogo **FALADO** (ex.: frase falada em japonês de um anime), o
SheetSage2 extraía uma "melodia" artificial da entonação da fala e o YuE2
**CANTARIA** a letra em português sobre ela — sairia um diálogo estilizado/
cantado, não dublagem natural. **Dublagem de DIÁLOGO continua no pipeline de
capítulos existente** (WhisperX → tradução → TTS com voz clonada →
sincronização no editor); o módulo de músicas é para CANTO (abertura,
encerramento, insert song).

## 2. O que o módulo vai oferecer (fase atual — S3/S6)

- Campo **style** por canção (com os defaults vencedores já no painel).
- **Presets de style salvos por usuário** (S6), com presets iniciais
  sugeridos:
  | Preset | Style sugerido |
  |---|---|
  | OP energico | `powerful anime opening, pop rock` |
  | Balada emocional feminina | `gentle emotional female vocals, soft orchestral anime ending ballad` |
  | J-rock masculino rasgado | `melancholic j-rock anime opening, high-pitched raspy male tenor vocals, strained emotional singing, mid-tempo alternative rock band` |
- Seed visível/editável por geração + armazenada no snapshot de params
  (reprodutibilidade).

## 3. Caminho A — ACE-Step: timbre por áudio de referência

**O que é:** ACE-Step 1.5 já instalado na máquina do dono
(`D:\Artificial Inteligence\Musics\ACE-Step-1.5`, API REST `localhost:8001`,
modelos em `checkpoints/`).

**O que resolve que o YuE2 não resolve:** o ACE-Step aceita
**`reference_audio_path`** — um clipe de áudio direciona o **timbre** da voz
cantada. Isso permite vozes "nomeadas": usar como referência, por exemplo, um
**stem vocal** de uma voz aprovada ou os **clipes de referência das vozes do
próprio Dub Vulpes** (`reference_voices`/`voices` — a biblioteca que já
existe no app).

**Parâmetros relevantes (API `POST /release_task`):**
`task_type: cover|text2music`, `audio_cover_strength` (1.0 = fidelidade
máxima à melodia), `reference_audio_path`/upload `reference_audio`,
`vocal_language: pt`, `seed`, `inference_steps` (turbo 8), `duration`
(10–600 s), `batch_size` (máx 8). Fluxo REST: submit → `POST /query_result`
polling → `GET /v1/audio` download. Exemplo pronto de cliente:
`ACE-Step-1.5\cover-studio\acestep_client.py`.

**Custo/benefício:** integração HTTP trivial (mais simples que o ComfyUI) e
controle real de timbre; em contrapartida, o alinhamento nota a nota do YuE2
(o que o dono aprovou como "vencedor" para covers) é mais rígido — o ACE-Step
re-renderiza a melodia com fidelidade configurável, não idêntica. Seria uma
**segunda engine** selecionável, não substituta.

**Status da decisão (19/11/2026):** continua FORA desta fase, mas a
**categoria Sing** nas Configurações → Engines já nasce preparada para
recebê-lo como segunda opção selecionável — mesma UX do seletor de timbre
(Seed-VC × Chatterbox): escolhe o motor da categoria + default por usuário.
Basta o dono aprovar para virar etapa do PLANO.md.

**UX quando incluído (desenho acordado com o dono em 19/11/2026):** ao
selecionar o motor ACE-Step no estúdio da canção, o painel de configurações
**TROCA** para os knobs dele (mesmo padrão do painel que troca entre
Seed-VC × Chatterbox na tela de timbre) e **TRAZ o seletor de vozes do
sistema**: a voz escolhida vai como `reference_audio` (timbre direcionado).
Knobs do ACE-Step: `audio_cover_strength` (fidelidade à melodia, 0–1),
`vocal_language: pt`, `inference_steps` (turbo 8), seed, duração. Os knobs
do YuE2 (temperature/top_p/top_k/repetition_penalty) NÃO se aplicam e ficam
escondidos — **cada motor da categoria Sing tem o próprio painel**.

## 4. Caminho C — Voz do sistema canta (STS sobre stem) — NO ESCOPO (19/11/2026)

**O que é:** segunda rota de geração do estúdio (etapa **S7** do
[PLANO.md](PLANO.md)). O timbre cantado não é gerado nem treinado: é o
**vocal ORIGINAL da música convertido** para o timbre de uma voz já clonada
do app pelo STS existente (Seed-VC V2 × Chatterbox VC), mixado de volta com
o instrumental.

**Fluxo:** música → Demucs (vocal + instrumental, S1) → **STS com a voz
escolhida** → mix vocal convertido + instrumental (volumes ajustáveis) →
cover com a voz clonada na MESMA coluna de resultados do YuE2.

- **Quais vozes:** qualquer voz LOCAL do app com clipe canônico
  (`voices.reference_audio_path` — chatterbox/qwen3/omnivoice/fish local) e
  as vozes de `reference_voices`. Nada de treino — a conversão segue o pitch
  do vocal original, preservando melodia e fraseado: o resultado é o cantor
  original cantando com o timbre da voz escolhida.
- **Controles:** knobs de calibração STS (os mesmos do Voice Lab / modal
  Voz de referência, sanitizados por `StsParams`) + `vocal_volume` /
  `instrumental_volume` do mix.
- **Limitações honestas:** os modelos STS são orientados a FALA — canto
  funciona, com qualidade variável por música; a música inteira (3–4 min)
  roda num passe só (timeout 1800 s); badge opcional de semelhança
  (`VoiceSimilarity`, CPU) para A/B do timbre.
- **Não viola a decisão "só YuE2":** o STS não é motor de música — é o
  conversor de timbre que o app já usa na dublagem, aplicado sobre o stem.

## 5. Caminho B — DiffSinger + OpenUtau: vozes nomeadas de verdade

**O que é:** bancos de voz de síntese de canto (tipo VOCALOID aberto) que
cantam qualquer letra sobre uma partitura/piano roll, com timbre fixo e
nomeado. Já existe no ecossistema do dono:

- **OpenUtau** instalado: `D:\Artificial Inteligence\Musics\Tools\OpenUtau\`
  (editor com piano roll, projetos `.ust/.ustx` — ex.:
  `Tools\rayearth_fraseA.ustx`).
- **Banco de voz BR instalado:** `Umidaji DS v110` (Team BRAPA, voice Patitu)
  em `Tools\OpenUtau\Singers\Umidaji_DS_v110\`, com phonemizer
  `DiffSingerBrapaPhonemizer.dll` + `dsdict-brapa.yaml`.
- Render de teste já feito: `D:\Artificial Inteligence\Musics\Rayearth
  Cover\fraseA_demo_diffsinger.wav`.

**O que resolve:** voz **fixa e nomeada** (a "voz da casa") com controle de
nota a nota — o piano roll do OpenUtau é exatamente o "editar as palavras
dentro da partitura" em nível máximo.

**Limitações:** fluxo separado do app (render offline no OpenUtau; sem API
trivial); exige partitura montada à mão (piano roll). Um protótipo de piano
roll web já existe no ecossistema (`ACE-Step-1.5\cover-studio\` — FastAPI na
porta 8765 com pYIN + piano roll editável com sílabas por nota) e é o
caminho natural para uma fase futura do módulo ("Partitura visual", depois
da S4 de ABC texto).

## 6. Onde encontrar mais vozes

| Caminho | Onde achar | Tipo |
|---|---|---|
| YuE2 (motor atual) | Não há catálogo — timbre amostrado; "mais vozes" = variar `style`/seed | — |
| **Voz do sistema (Caminho C — S7)** | As vozes já clonadas do app (locais com clipe canônico) + `reference_voices` | Timbre por conversão sobre o vocal original |
| DiffSinger (OpenUtau) | **Team BRAPA** (teambrapa.com.br — vozes BR como Umidaji), comunidade DiffSinger/UTAU (repositórios públicos de bancos) | Vozes nomeadas prontas |
| ACE-Step | Qualquer clipe vocal serve de `reference_audio` (stem vocal de uma música, clipe de voz do próprio app) | Timbre por referência |
| Dub Vulpes | `reference_voices`/`voices` do app (clipes de referência já validados pelo dono) | Timbre por referência (via Caminho C AGORA; via caminho A/ACE-Step no futuro) |

## 7. Como criar voz nova (por caminho)

| Caminho | Como criar |
|---|---|
| YuE2 | Não há treino local — "criar voz" = engenhar `style` + achar seed boa e **salvar como preset** |
| **Voz do sistema (Caminho C)** | Nada de criação específica: toda voz clonada do app já canta — clone pela tela Vozes (upload/clipe → voz local ou de referência) e ela aparece no seletor da S7 |
| ACE-Step | Apontar `reference_audio` para um clipe/stem vocal da voz desejada (nada de treino) |
| DiffSinger | Treinar um banco de voz (dataset vocal limpo + treino DiffSinger) — fluxo pesado, fora do escopo local hoje; alternativa pragmática: adotar bancos da comunidade (Team BRAPA) |

## 8. Recomendação do planejador (atualizada em 19/11/2026)

1. **Agora (S3/S6):** YuE2 + presets de style + seed por canção — é o que o
   dono já domina e aprovou.
2. **Agora também (S7):** **Caminho C — voz do sistema canta** (decisão do
   dono em 19/11/2026): Demucs + STS com as vozes clonadas do app + mix —
   canta com as vozes do sistema sem treino e sem motor novo.
3. **Depois, se o dono quiser timbre fixo NA GERAÇÃO:** segunda engine
   **ACE-Step** com `reference_audio` ligado às vozes de referência do
   próprio app (integração REST simples; reusa `reference_voices`) — exige
   revogar a decisão de 18/11 ("não integrar ACE-Step nesta fase").
4. **Fase futura (vozes da casa / partitura visual):** piano roll (port do
   protótipo Cover Studio) + avaliar DiffSinger/OpenUtau para vozes nomeadas
   reais (Umidaji/Team BRAPA como ponto de partida).
