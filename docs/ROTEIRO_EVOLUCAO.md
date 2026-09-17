# Roteiro de Evolução — fishDub

> **Escopo:** plano de implementação das novas frentes (transcrição WhisperX, TTS
> multi-provedor com ElevenLabs, TTS/STS locais, conversão de timbre, nova página
> inicial e modelo de assinatura/licença) **dentro do Laravel/PHP atual**, na ordem
> correta de dependências, para **só depois** empacotar como desktop (NativePHP v2 —
> ver `ANALISE_DESKTOP.md`).
>
> **Data:** 2026-09-04 (rev. 3 — Fish Speech no plano Free/uso pessoal; tiers Free × Premium) · **Documentos-irmãos:** `DOCUMENTACAO_TECNICA.md`, `ANALISE_DESKTOP.md`

---

## 0. Decisões de arquitetura FECHADAS (rev. 2 e 3)

| Papel | Motores | Observações |
|---|---|---|
| **TTS (nuvem)** | Fish Audio API (S2.1-Pro) · ElevenLabs API (`eleven_multilingual_v2` default, `eleven_v3` opt-in) | BYO key do usuário |
| **TTS (local)** | **Chatterbox Multilingual V3** (MIT, finetune pt-BR) · **Fish Speech local V1 (OpenAudio S1-mini) e V2 (S2/S2-Pro)** | ⚠️ Fish Speech: licença **não-comercial** → motor do plano **Free/uso pessoal** com aviso NC (§7.3) |
| **STS (conversão de timbre)** | **ChatterboxVC** (`ChatterboxVC.generate()`, MIT) · **Seed-VC V2** (zero-shot, GPL-3.0 por processo separado) | Default: **Chatterbox V3 para TTS e STS** |
| **Default de fábrica** | TTS = Chatterbox V3 · STS = Chatterbox V3 | Um único modelo residente cumpre os dois papéis (menos VRAM/disco) |

Fora do escopo atual: Piper/Kokoro como TTS local (catalogados como fallback ultraleve
futuro), ElevenLabs Speech-to-Speech (pode entrar depois como opção de qualidade),
RVC/Applio (plan B do STS local, caso Seed-VC/ChatterboxVC decepcionem na POC).

**MulliVC**: mantido apenas como **referência de qualidade** (paper sem código/pesos
públicos — 0 modelos/0 Spaces no HF, sem reimplementação comunitária).

**Planos (decisão rev. 3):**
- **Free** (login e senha obrigatórios, sem custo): acesso ao editor completo e ao
  **Fish Speech local V1/V2 para uso pessoal** — ao selecionar o motor, o usuário aceita
  o aviso de que **áudios gerados não podem ser comercializados** (§7.3). Estratégia
  `tts` apenas; STS bloqueado.
- **Premium** (assinatura): demais motores TTS (Chatterbox V3, Fish Audio API,
  ElevenLabs API) + estratégia **TTS+STS** e STS manual.
- Default de fábrica: **Chatterbox V3 (TTS e STS)** no Premium; no Free o default
  efetivo é **Fish Speech** (único motor do plano).

---

## 1. Visão geral das frentes

| # | Frente | Valor para o produto | Complexidade | Fase |
|---|--------|----------------------|:---:|:---:|
| 1 | **Transcrição WhisperX** | Fecha o ciclo da dublagem sem SRT externo: vídeo → texto → vozes → mix | Média | 1 |
| 2 | **Nova página inicial** | Identidade de produto (hoje cai na Welcome do Laravel) | Baixa | 2 |
| 3 | **TTS multi-provedor (Fish + ElevenLabs) + vozes unificadas** | Usuário escolhe provedor; uma voz serve em todos os motores | Média | 3 |
| 4 | **TTS local (Chatterbox V3 + Fish Speech)** | Geração sem chave de API — pré-requisito do instalador; Fish Speech vira o motor do plano Free | Média/Alta | 4 |
| 5 | **STS — troca de timbre (ChatterboxVC + Seed-VC)** | "TTS qualquer + timbre da voz escolhida" e "performance humana + timbre" | Alta | 5 |
| 6 | **Assinatura / licença de uso** | Monetização: planos, chave de licença, ativação, gating | Média/Alta | 6 |
| 7 | **Empacotamento desktop** | Instalador "só instalar e usar" (NativePHP v2 + micromamba) | Alta | 7 |

Princípio de ordenação (pedido explícito): **tudo novo é feito no PHP/Laravel
primeiro**; o desktop é a última fase e apenas *empacota* o que já funciona.

### Dependências entre fases

```
F0 Fundações (interfaces TTS/STS, vozes canônicas, settings, lockfile, segurança)
 ├──→ F1 Transcrição WhisperX ........ independente após F0
 ├──→ F2 Landing page ................ independente (pode rodar em paralelo)
 ├──→ F3 Multi-provedor TTS + vozes .. precisa das interfaces e do modelo de vozes da F0
 │       └──→ F4 TTS local ........... reusa interface + Model Registry
 │              └──→ F5 STS .......... reusa vozes canônicas + Model Registry
 ├──→ F6 Licenciamento ............... independente após F0
 └──────────────────────────────────→ F7 Desktop (consome todas)
```

### Estimativa total (1 desenvolvedor, dias úteis aproximados)

| Fase | 0 | 1 | 2 | 3 | 4 | 5 | 6 | 7 | **Total** |
|------|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:---:|
| Dias | 3–5 | 4–7 | 1–2 | 4–6 | 6–10 | 7–12 | 5–8 | 10–20 | **~40–70** |

---

## 2. Fase 0 — Fundações (pré-requisito de tudo)

### 2.1 Segurança (urgente, independente do roteiro)
- [ ] **Revogar** o token do Hugging Face hardcoded em `resources/python/audio-split.py:42`
      e ler de variável de ambiente (`FISHDUB_HF_TOKEN`).
- [ ] Confirmar que `.env`, `dev-certs-server.crt/.key` estão fora de controle
      de versão (`.gitignore`).

### 2.2 Interfaces de provedor TTS e STS

```
app/Services/Tts/
 ├── TtsProvider.php        # interface: gerar áudio a partir de TEXTO
 ├── TtsManager.php         # resolve engine por config + settings do usuário
 ├── FishAudioTts.php       # move o atual (API compatível)
 ├── ElevenLabsTts.php      # F3
 ├── ChatterboxTts.php      # F4 (local, via Model Registry)
 └── FishSpeechTts.php      # F4 (local, via Model Registry)

app/Services/Sts/
 ├── StsProvider.php        # interface: converter áudio → áudio com timbre da voz
 ├── StsManager.php
 ├── ChatterboxVcSts.php    # F5 (local)
 └── SeedVcSts.php          # F5 (local, processo separado — GPL-3.0)
```

```php
interface TtsProvider
{
    public function name(): string;                                  // 'fish', 'elevenlabs', 'chatterbox', 'fishspeech'
    public function isConfigured(?User $user): bool;                 // tem chave? modelo baixado/carregado?
    public function tts(string $text, Voice $voice, string $style): string; // binário de áudio
    public function listVoices(?User $user): array;
}

interface StsProvider
{
    public function name(): string;                                  // 'chatterbox_vc', 'seedvc'
    public function isReady(): bool;                                 // modelo carregado?
    public function convert(string $audioPath, Voice $voice): string; // áudio convertido p/ o timbre da voz
}
```

- `config/engines.php`: registro de engines TTS/STS + defaults (`chatterbox`).
- `settings` (`user_id`, `key`, `value` encrypted): chaves de API por usuário,
  engines padrão, estratégia de geração (ver §8).

### 2.3 Modelo de vozes unificado (detalhado no §6 — migrações já saem na F0)
- Migration `voices`: adicionar `provider` (deprecated na sequência), `reference_audio_path`
  (obrigatório p/ engines locais/STS) e `example_text`.
- Migration `voice_bindings`: `{voice_id, provider, provider_voice_id nullable, status, metadata}`.

### 2.4 Python controlado
- [ ] `resources/python/requirements.txt` (lockfile — hoje não existe).
- [ ] `--device auto|cuda|cpu|dml` no `audio-split.py` (remove o `-d cuda` fixado do Demucs).

### 2.5 Critérios de aceite
- Gerar áudio via Fish **exatamente como hoje** (regressão zero).
- Engines registráveis via config; provider fake em teste.
- Pint + PHPUnit verdes.

---

## 3. Fase 1 — Transcrição de áudio com WhisperX

**Objetivo:** o usuário sobe o vídeo original e, com um clique, obtém a transcrição
com timestamps, criando automaticamente os clips de dublagem. Elimina a dependência
de SRT externo — hoje o elo que falta no fluxo ponta a ponta.

### 3.1 Python
Novo modo no `audio-split.py` (a dependência `whisperx` **já existe** no env para o
modo `--split` de diarização):

```
audio-split.py --transcribe input.wav --model medium --language pt --device auto --out output.json
```

- Saída JSON: segmentos `[{start, end, text, words[]}]` + SRT gerado junto.
- `--model`: `small` (~500 MB) / `medium` (~1,5 GB) / `large-v3` (~3 GB) — download
  on demand com cache em `storage/app/models/` (no desktop vira `models-cache/`).
- **Hardware:** o backend do WhisperX (ctranslate2/faster-whisper) só tem CPU e CUDA —
  **não existe DirectML**. Máquina AMD/Intel GPU cai para CPU (funciona, mais lento).

### 3.2 Backend (padrão do projeto: job + status + polling)
- Migration `chapter_transcriptions`: `chapter_id`, `user_id`, `status`
  (`pending|ready|failed`), `error`, `language`, `model`, `srt_path`, `json_path`,
  `segments_count`, `completed_at`.
- Job `TranscribeChapterAudio` (queue `database`, timeout 3600): temp workdir →
  `Process` python → grava JSON+SRT → status machine (`SplitClipStems` é o template).
- Rotas:
  - `POST /projects/{project}/chapters/{chapter}/transcribe` (`chapters.transcribe`)
  - `GET  .../transcribe/{transcription}/status` — polling
  - `GET  .../transcribe/{transcription}/srt` — download
  - `POST .../transcribe/{transcription}/apply` — cria clips na track alvo a partir
    dos segmentos (modelo Vegas: `start_time`/`end_time` = posição, `media_offset` = janela).
- Reaproveitar `SubtitleParser::parseSrt()` para o `apply`.

### 3.3 Frontend
- Botão "Transcrever áudio" no painel do capítulo → modal (modelo, idioma, diarização
  opcional) → progresso por polling → preview dos segmentos → "Criar clips".

### 3.4 Critérios de aceite
- Vídeo MKV/MP4 → 1 clique → clips com texto e tempos corretos → gerar TTS → mixdown, sem sair do app.
- Falha em máquina sem NVIDIA tratada (CPU: avisar tempo estimado maior).

---

## 4. Fase 2 — Nova página inicial (quick win)

- Substituir `resources/js/Pages/Welcome.jsx` por landing de produto:
  hero + CTAs, fluxo em 4 passos (Transcrever → Separar → Gerar vozes → Mixar),
  grid de features (editor Vegas-like, stems, TTS multi-engine, STS "em breve"),
  teaser de planos **Free (uso pessoal, sem chave) × Premium** (conecta com F6),
  rodapé.
- Identidade: tema escuro + acento, wordmark "fishDub" em SVG, `og:image`.
- Sem deps novas (Tailwind + lucide-react).

**Critérios:** `/` exibe a landing; responsivo; sem regressão em login/dashboard.

---

## 5. Fase 3 — TTS multi-provedor (Fish + ElevenLabs)

### 5.1 Adapter `ElevenLabsTts`
- Base `https://api.elevenlabs.io`, header `xi-api-key` (mesmo estilo cURL do `FishAudioApi`).
- `POST /v1/text-to-speech/{voice_id}` → mp3: `model_id` = `eleven_multilingual_v2`
  (default, estável) ou `eleven_v3` (expressivo, audio tags); `voice_settings`
  {stability, similarity_boost, style, use_speaker_boost, speed}.
- Estilos existentes (`STYLES` do `FishAudioTts`) → presets de `voice_settings` (v2)
  ou audio tags (v3).
- `GET /v1/voices` → mesma UX de "adotar voz" (`voices.search/adopt`).
- Clonagem: `POST /v1/voices/add` espelhando o fluxo `voices.clone` — **usando o áudio
  canônico da voz** (§6).

### 5.2 UI de configurações
- Página "Configurações": chaves por provedor (encrypted, máscara `sk-...1234`),
  **engine TTS padrão**, **engine STS padrão**, **estratégia de geração** (§8).
  Motores Premium aparecem com cadeado + tooltip "Requer plano Premium" quando o
  usuário está no Free (§11.3); Fish Speech exibe o badge "uso pessoal — não comercial".

### 5.3 Critérios de aceite
- Gerar clip com voz ElevenLabs e com voz Fish no mesmo projeto, trocando só a voz/engine.
- Voz clonada ElevenLabs aparece em `voices.mine`.
- Chave nunca trafega para o frontend.

---

## 6. Arquitetura de vozes unificadas (a solução da incompatibilidade)

**Problema:** cada motor representa "voz" de um jeito incompatível:

| Motor | Representação da voz |
|---|---|
| Fish Audio API | `reference_id` (modelo no servidor deles) |
| ElevenLabs API | `voice_id` (voz no servidor deles) |
| Chatterbox (TTS e VC) | áudio de referência (~10 s) |
| Fish Speech local | áudio de referência (+ texto opcional) |
| Seed-VC | áudio de referência (1–30 s) |

**Solução: voz canônica + bindings.** A identidade da voz vive **no fishDub**, não
nos provedores:

```
voices (voz canônica — 1 por identidade)
 ├── user_id, name, avatar, description
 ├── reference_audio_path  ← clipe de 10–30 s, limpo — a identidade PORTÁVEL
 └── example_text          ← transcrição do clipe (Chatterbox/Fish Speech/clone)

voice_bindings (1:N — a mesma voz habilitada em N provedores)
 ├── voice_id
 ├── provider enum('fish','elevenlabs','chatterbox','fishspeech','seedvc')
 ├── provider_voice_id nullable  ← só cloud (reference_id / voice_id)
 ├── status ('ready'|'missing'|'error')
 └── metadata json
```

### 6.1 Regras
1. **Criar voz uma vez** (upload/gravação de 10–30 s) → funciona **imediatamente**
   com todos os engines locais (Chatterbox TTS, ChatterboxVC, Seed-VC, Fish Speech)
   e fica pronta para habilitar em Fish/ElevenLabs com **1 clique** (o sistema clona
   usando o mesmo áudio canônico e guarda o id retornado no binding).
2. **Adotar voz de catálogo** (Fish/ElevenLabs) → cria voz com binding cloud e
   **sem áudio canônico** → UI marca "exclusiva do provedor X". Se a API expuser
   preview/sample da voz, baixar automaticamente como áudio canônico (a voz vira
   portável); senão, o usuário pode anexar um clipe depois.
3. **Resolução na geração:**
   - Modo **só TTS**: voz → binding da engine TTS ativa. Cloud sem binding → ação
     inline "Habilitar voz em {provedor}" (1 clique). Local → usa `reference_audio_path`
     (obrigatório existir).
   - Modo **TTS+STS**: TTS (qualquer engine) gera → STS converte o timbre usando o
     **áudio canônico da MESMA voz** → timeline. A identidade final vem sempre do
     áudio canônico ⇒ **qualquer voz funciona com qualquer engine TTS** neste modo.
     Voz sem áudio canônico (cloud-only): badge "STS indisponível" no seletor; o clip
     gera em modo só-TTS com aviso.
4. **Performance humana (F5)**: mesma mecânica — o "performer" é o usuário gravando;
   o STS aplica o áudio canônico da voz escolhida.
5. Deletar binding ≠ deletar voz; trocar de engine não invalida vozes.

### 6.2 Benefícios
- Uma única lista de vozes na UI, com badges por engine (`Fish ✓ ElevenLabs ✓ Local ✓ STS ✓`).
- Troca de engine a qualquer momento sem perder vozes.
- O modo TTS+STS uniformiza a identidade sonora entre engines (o timbre final é
  sempre o da voz canônica).

---

## 7. Fase 4 — TTS local (Chatterbox V3 + Fish Speech)

**Objetivo:** gerar voz sem nenhuma chave de API — pré-requisito do instalador.
(Decisão rev. 2: Piper/Kokoro ficam fora do escopo, catalogados como fallback futuro.)

### 7.1 Chatterbox Multilingual V3 (default local)
- MIT · 0.5B params · 23+ idiomas com **finetunes dedicados pt-BR e pt-PT** ·
  clonagem zero-shot (~10 s) · controles `exaggeration`/`cfg_weight` (fala dramática:
  cfg ~0.3 + exaggeration ~0.7) · tags paralinguísticas `[chuckle] [laugh] [cough]`
  (Turbo/Nano) · `cfg_weight=0` mitiga sotaque quando idioma da referência difere.
- Uso: `ChatterboxTTS.from_pretrained(device).generate(text, audio_prompt_path, exaggeration, cfg_weight)`.
- Download ~2 GB (on demand, tela "Modelos locais").
- **Motor default de fábrica para TTS e STS** — um modelo residente cumpre dois papéis.

### 7.2 Fish Speech local (V1 e V2)
- V1 = **OpenAudio S1 / S1-mini** (0.5B mini, roda local com facilidade; ~20 GB disco
  para o S1 grande); V2 = **S2 / S2-Pro** (mar/2026, ~4.4B, Dual-AR, engine SGLang,
  fine-tuning incluso).
- Uso: servidor local do repo `fish-speech` (API HTTP própria) embrulhado pelo driver
  `FishSpeechTts`, ou comando CLI no env gerenciado.
- Excelente qualidade pt-BR (mesma família do S2.1-Pro da API que o app já usa).

### 7.3 ⚠️ LICENÇA — decisão rev. 3: inclusão restrita ao uso pessoal (plano Free)
- Pesos **S1-mini: CC-BY-NC-SA-4.0**; **código + S2: Fish Audio Research License** —
  pesquisa/não-comercial. A restrição inclui **o áudio gerado**: uso comercial exige
  **licença escrita da Fish Audio** (ou a API paga, que o app já usa).
- **Decisão:** incluir o Fish Speech mesmo assim, como **motor do plano Free/uso
  pessoal** (§11.3), com quatro salvaguardas:
  1. **Aviso de não-comercialização ao selecionar o motor** (modal obrigatório, aceite
     registrado em `users.nc_fish_speech_ack_at`): *"Áudios gerados por este modelo
     **não podem ser usados comercialmente** (licença CC-BY-NC-SA / Fish Audio Research
     License). Ao continuar, você declara uso **pessoal**."* Só o botão "Aceito"
     habilita o motor; badge permanente **"uso pessoal — não comercial"** ao lado do
     motor em toda a UI (seletor, configurações, tela de modelos).
  2. **Pesos nunca embutidos no instalador**: download on-demand a partir da fonte
     original (HF) exibindo os termos — o fishDub facilita o acesso, não redistribui.
  3. **Motor confinado ao contexto pessoal**: é o motor de entrada sem custo e sem
     chave de API; **não** é vendido como feature premium. Quem precisa comercializar
     o áudio usa Chatterbox (MIT) ou a API Fish Audio.
  4. **Kill-switch remoto**: flag `plans.features.fish_speech_local` permite desativar
     o motor por plano sem release novo, caso a interpretação da licença mude.
- **Risco residual (médio):** "não-comercial" pode ser lido de forma ampla (plano Free
  como funil de um produto pago). Mitigado pelos itens acima; o caminho definitivo
  continua sendo **negociar com a Fish Audio** a liberação comercial no futuro.

### 7.4 Gestão de downloads (tela "Modelos locais")
- Lista (engine, modelo, tamanho), download com progresso, hash de integridade,
  versão — em `storage/app/models/` (desktop: `models-cache/`).

### 7.5 Critérios de aceite
- Instalação limpa, sem chave: gerar clip pt-BR com Chatterbox V3.
- Fish Speech local opcional, baixado por demanda, habilitado só após o aceite do
  aviso de não-comercialização (§7.3).

---

## 8. Estratégia de geração — só TTS × TTS+STS (regras do usuário)

Configuração por usuário, na tela de Configurações:

| Setting | Valores | Default |
|---|---|---|
| `generation_strategy` | `tts` \| `tts_sts` | `tts` |
| `default_tts_engine` | `fish` \| `elevenlabs` \| `chatterbox` \| `fishspeech` | `chatterbox` |
| `default_sts_engine` | `chatterbox_vc` \| `seedvc` | `chatterbox_vc` |

> **Gating de planos (rev. 3):** qualquer engine TTS ≠ `fishspeech` e a estratégia
> `tts_sts` exigem plano **Premium** (§11.3). No Free, o seletor mostra apenas Fish
> Speech (com badge "uso pessoal"). Defaults efetivos: Premium =
> `chatterbox`/`chatterbox_vc` (de fábrica); Free = `fishspeech`/`tts` (única opção).

### 8.1 Pipeline por estratégia
- **`tts` (apenas TTS):** gera a voz com a engine TTS escolhida → coloca na timeline.
- **`tts_sts` (TTS + STS):** gera a voz com a engine TTS escolhida → **converte o
  timbre com a engine STS** (usando o áudio canônico da voz) → só então coloca na
  timeline. O STS é um passo de encadeamento dentro do mesmo job `GenerateClipAudio`
  (o áudio intermediário entra no histórico junto com o final).

### 8.2 Critérios de aceite
- Trocar a estratégia muda o pipeline sem recarregar a página/editor.
- Em `tts_sts`, o áudio final tem o timbre da voz canônica mesmo com engine TTS distinta.
- Falha no passo STS → clip fica com o áudio TTS + aviso (não perde o trabalho).

---

## 9. Gestão de modelos locais — carregamento e descarga (Model Registry)

Aplica-se a: Chatterbox V3, Fish Speech local, Seed-VC (e WhisperX na F1).

### 9.1 UX (regras definidas pelo usuário)
1. **Entrada na tela de edição**: para cada engine padrão ativa ainda não carregada,
   o sistema carrega exibindo overlay bloqueante:
   **"Carregando modelo {nomeDoModelo}, aguarde..."** (polling de status até `ready`).
2. **Troca de engine nas Configurações**: descarrega o modelo carregado e sobe o novo
   (mesma tela de carregamento).
3. **Regra do Chatterbox (compartilhado por TTS e STS)**: como é usado nos dois
   papéis, **só descarrega se o usuário mudar AMBOS** (TTS e STS) para engines
   diferentes de Chatterbox. Implementação por **ref-count por papel**
   (`acquire(role)` / `release(role)`; descarrega quando o contador chega a 0).
4. Modelos ficam **residentes entre clips** (não recarregar por geração).
5. Nomes amigáveis mapeados: "Chatterbox Multilingual V3", "Fish Speech S2-Pro",
  "Seed-VC V2", "WhisperX medium".

### 9.2 Implementação
- **Model Registry no runner Python** (sidecar FastAPI — o "ai-runner" da F7, mas
  introduzido já na F4 para TTS local):
  - `GET  /models/status` → `{engine: 'idle'|'loading'|'ready', progress, vram}`
  - `POST /models/load` `{engine, role}` / `POST /models/unload` `{engine, role}`
  - Mantém modelos em memória entre chamadas (evita reload a cada clip).
- **PHP**: service `LocalModelManager` conversando com o sidecar + estado espelhado
  em cache p/ o polling do frontend; `TtsProvider`/`StsProvider` locais esperam
  `ready` (ou disparam load) antes de gerar.
- Boot do sidecar: junto do `queue:work` (mesmo padrão de processo gerenciado que o
  desktop usará via ChildProcess).

---

## 10. Fase 5 — STS: conversão de timbre (ChatterboxVC + Seed-VC)

**Fluxo "performance humana + timbre clonado"** (resolve a falta de modelos
expressivos): o usuário grava a própria leitura atuando → STS troca o timbre pela voz
escolhida → resultado entra no histórico do clip (UX `clips.history`/`history.use`).

### 10.1 Motores
1. **ChatterboxVC** (default): `ChatterboxVC.from_pretrained(device).generate(audio,
   target_voice_path)` — MIT, mesmo pacote do TTS (um modelo, dois papéis), finetune pt-BR.
   A preservação de performance no modo VC não está documentada → validar na POC.
2. **Seed-VC V2** (`hubert-bsqvae-small`): zero-shot com 1–30 s de referência (as vozes
   canônicas do fishDub!), melhor da família em suprimir traços do falante original,
   modo anonimização, tempo real (~400 ms). **GPL-3.0** → obrigatoriamente **processo
   separado** (subprocess/sidecar próprio) e distribuição com fonte+licença do
   componente; **repositório arquivado desde nov/2025** (correções = fork próprio).
   Integração: `SeedVCWrapper` (classe Python oficial) em shim próprio ou subprocess CLI.

### 10.2 POC comparativa (antes de fechar a UI)
Mesmo par fonte/referência pt-BR em: **ChatterboxVC × Seed-VC V2**, com **MulliVC**
(demo page) como gabarito de ouvido. Critérios: identidade de timbre, preservação de
emoção, artefatos, velocidade na GPU alvo.

### 10.3 Backend/UI
- Job `ConvertClipVoiceSts` (clip → novo arquivo → histórico do clip) — usado tanto
  pelo pipeline `tts_sts` (§8) quanto pela ação manual "Converter com STS".
- UI: botão no clip → modal (engine, voz, transpose/ajustes do engine) + (v2)
  gravação no navegador por clip (MediaRecorder).
- Ética: consentimento do titular da voz clonada (aviso + ToS).

---

## 11. Fase 6 — Assinatura / licença de uso

**Um núcleo serve dois contextos:** (a) web/SaaS público e (b) app desktop validando
contra o servidor central.

### 11.1 Modelo de dados
- `plans`: `code`, `name`, `price_cents`, `features` json, `limits` json
  (ex.: `{max_projects, exports_mes, engines:[...], sts: bool, fish_speech_local: bool}`).
- `licenses`: `user_id` nullable, `key` única, `plan_code`, `status`
  (`trial|active|past_due|canceled`), `expires_at`.
- `license_activations`: `license_id`, `fingerprint`, `hostname`, `platform`,
  `activated_at`, `last_seen_at`, `revoked_at` — limite de N dispositivos/plano.
- `payments`/`subscriptions` (gateway_id, status, payload).

### 11.2 Núcleo técnico
- Middleware `EnsureLicense` gateando features/rotas (web + API desktop).
- Ativação: `POST /api/license/activate {key, fingerprint}` → **token assinado
  Ed25519 (libsodium)** com plano, features, expiração, fingerprint. Desktop valida
  **offline** com chave pública embutida, grace period e revalidação periódica.
- Admin: painel (Filament opcional; MVP = geração manual de chaves).
- Pagamentos (6b): Stripe ou Mercado Pago/Pagar.me (BR/PIX) → webhook ativa licença.
- **Free também exige login** (conta criada in-app; no desktop, tela de login no
  primeiro boot). É o que amarra o aceite NC do Fish Speech ao usuário (§7.3) e
  alimenta a conversão Free → Premium. Grace period offline de login: 7 dias.

### 11.3 Gating de planos (rev. 3 — Free × Premium)

| Recurso | Free | Premium |
|---|---|---|
| Login (obrigatório nos dois planos) | ✔ | ✔ |
| Editor + stems + mixdown + transcrição WhisperX | ✔ | ✔ |
| **Fish Speech local V1/V2** (uso pessoal, aceite NC §7.3) | ✔ | ✔\* |
| Chatterbox V3 (TTS local) | — | ✔ |
| Fish Audio API / ElevenLabs API (BYO key) | — | ✔ |
| Estratégia **TTS+STS** + STS manual | — | ✔ |
| Batch/treinos (futuro "Studio") | — | — |

O Free é o **tier de entrada para uso pessoal**: sem custo e sem chave de API, o
usuário dubla projetos pessoais com Fish Speech — e migra para Premium quando precisa
dos demais motores ou do modo TTS+STS.

\* No Premium o Fish Speech continua disponível **apenas com o mesmo aceite NC**
(áudios não-comerciais); quem gera para comercializar usa Chatterbox (MIT) ou a API.
(Ajustável via `plans.features.fish_speech_local` se preferir confinar 100% ao Free.)

### 11.4 Critérios de aceite
- Licença expirada → features bloqueadas com aviso, **dados preservados**.
- Ativar/desativar dispositivo; limite respeitado.
- Token offline deixa de valer após revogação dentro da janela de tolerância.
- Conta Free gera com Fish Speech **somente após** o aceite NC (registro em
  `users.nc_fish_speech_ack_at`); engines Premium e `tts_sts` bloqueadas com cadeado.
- Downgrade Premium → Free: projetos e vozes preservados; clips existentes intactos,
  novas gerações restritas ao Fish Speech + estratégia `tts`.

---

## 12. Fase 7 — Empacotamento desktop (NativePHP v2)

Conforme `ANALISE_DESKTOP.md` (estratégia A). Novidades herdadas das fases:

1. **Lockfile por perfil**: `lite` (Chatterbox + stems MDX), `core` (+ WhisperX +
   Seed-VC), `full` (+ Fish Speech local + CUDA torch). **Pesos do Fish Speech nunca
   vão no instalador**: download on-demand a partir da fonte original com aceite NC
   (§7.3); o kill-switch do motor responde ao plano/licença.
2. **Downloads on-demand**: modelos Whisper, Chatterbox, Fish Speech, Seed-VC —
   pela tela "Modelos locais" (§7.4), apontando para `%APPDATA%/models-cache`.
3. **Splash bootstrap estendido**: detectar GPU (`nvidia-smi`) → CUDA/DirectML/CPU
   e instalar o perfil certo; incluir boot do sidecar ai-runner (§9.2).
4. **Licença**: checagem do token Ed25519 na inicialização (F6).

Entregáveis: instalador Windows assinado (NSIS/Inno), POC driver Tauri, auto-update,
canal beta Pinokio se desejado.

---

## 13. Matriz de hardware consolidada (após todas as fases)

| Recurso | CPU | DirectML (AMD/Intel GPU) | CUDA (NVIDIA) |
|---|:-:|:-:|:-:|
| Stems MDX (2-stem/ensemble) | ✔ lento | ✔ | ✔ |
| Demucs (efeitos) | ✔ lento | parcial | ✔ (F0 conserta o `-d cuda` fixo) |
| **WhisperX transcrição** | ✔ lento | ✖ (sem DirectML) | ✔ |
| Diarização pyannote | ✔ | ✖ | ✔ |
| **Chatterbox TTS/VC** | ✔ lento | parcial (torch-dml) | ✔ |
| **Fish Speech local (S1-mini/S2)** | ✔ (mini) | parcial | ✔ (S2 recomendado) |
| **Seed-VC** | ✔ lento | ✖ | ✔ |
| RVC inferência (plan B) | ✔ lento | ✖ | ✔ |
| RVC treino (plan B) | ✖ | ✖ | **obrigatório** |

---

## 14. Riscos transversais

1. **Licença do Fish Speech local** (§7.3) — mitigado na rev. 3: motor restrito ao
   uso pessoal (plano Free) com aceite NC registrado por usuário, pesos apenas
   on-demand e kill-switch por plano; **risco residual médio** enquanto não houver
   acordo escrito com a Fish Audio. Chatterbox (MIT) segue como default do Premium.
2. **Seed-VC GPL-3.0 + arquivado** — isolamento por processo é mandatório; correções
   futuras por fork próprio; MIT ChatterboxVC reduz a exposição.
3. **fairseq/deps no Python 3.12** — pinar env em 3.10/3.11 (F0).
4. **TTS síncrono + modelos locais** — latência por clip; Model Registry residente
   (§9) e sidecar FastAPI resolvem.
5. **Crescimento do instalador** — perfis de lockfile + downloads on-demand.
6. **Custo/limites dos provedores cloud** — BYO keys; tratar 429.
7. **Ética de clonagem de voz** — consentimento + ToS (§10.3).
8. **WhisperX sem DirectML** — expectativa de tempo clara em máquinas sem NVIDIA.

## 15. Decisões pendentes

- [x] **Fish Speech local — RESOLVIDO (rev. 3)**: incluído como motor do plano
      Free/uso pessoal, com aviso de não-comercialização ao selecionar (§7.3);
      negociação com a Fish Audio segue como caminho futuro para liberar uso comercial.
- [ ] F5: confirmar na POC se ChatterboxVC preserva performance em nível suficiente
      (senão Seed-VC vira default).
- [ ] F6: preços/planos, gateway (Stripe × Mercado Pago/Pagar.me), limite de dispositivos.
- [ ] F2: landing PT-BR apenas ou i18n desde o início.

## 16. Referências

- [Chatterbox — GitHub (MIT)](https://github.com/resemble-ai/chatterbox) · [Chatterbox Multilingual](https://resemble.ai/learn/models/chatterbox-multilingual) · [example_vc.py](https://github.com/resemble-ai/chatterbox/blob/master/example_vc.py)
- [Seed-VC — GitHub (GPL-3.0)](https://github.com/Plachtaa/seed-vc) · [seed_vc_wrapper.py](https://github.com/Plachtaa/seed-vc/blob/main/seed_vc_wrapper.py) · [Pesos (HF)](https://huggingface.co/Plachta/Seed-VC) · [Demos](https://plachtaa.github.io/seed-vc/)
- [fish-speech — GitHub](https://github.com/fishaudio/fish-speech) · [S1-mini (HF)](https://huggingface.co/fishaudio/s1-mini) · [Blog S2 "open source"](https://fish.audio/blog/what-we-mean-by-open-source-for-s2/) · [Self-hosting docs](https://docs.fish.audio/developer-guide/self-hosting/introduction) · [Issue #1096 (licença comercial)](https://github.com/fishaudio/fish-speech/issues/1096)
- [MulliVC — paper](https://arxiv.org/abs/2408.04708) · [Demo page](https://mullivc.github.io/) · [HF paper (0 modelos vinculados)](https://huggingface.co/papers/2408.04708)
- [ElevenLabs — Models](https://elevenlabs.io/docs/overview/models) · [TTS](https://elevenlabs.io/docs/overview/capabilities/text-to-speech) · [API Pricing](https://elevenlabs.io/pricing/api)
- [Applio (plan B RVC)](https://github.com/IAHispano/Applio) · [rvc-python](https://github.com/daswer123/rvc-python)
- Documentos-irmãos: `DOCUMENTACAO_TECNICA.md`, `ANALISE_DESKTOP.md`
