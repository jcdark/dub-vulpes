# Task T5 — STS (troca de timbre) e estratégia mista TTS+STS

> **Depende de:** T4 (job assíncrono + Model Registry + Configurações) · **Item do pedido:** #3 · **Fase do roteiro:** F5 (§10) + §8 (estratégia de geração)

## Objetivo

Implementar o **ChatterboxVC** como motor STS e a **estratégia de geração
mista** definida pelo usuário:

- **`tts` (apenas TTS):** gera a voz com a engine TTS escolhida → coloca na
  timeline (comportamento já existente da T4).
- **`tts_sts` (TTS + STS):** gera a voz com a engine TTS escolhida → **converte
  o timbre com a engine STS usando o áudio canônico da voz** → só então coloca
  na timeline. A identidade final vem sempre da voz canônica, portanto
  **qualquer voz funciona com qualquer engine TTS** neste modo.

Inclui também a ação manual **"Converter com STS"** (trocar o timbre de um áudio
já existente — a base do fluxo "performance humana + timbre clonado").

## Contexto do projeto (estado atual — após T4)

- `GenerateClipAudio` job assíncrono com `strategy` já persistido em
  `clip_generations` (default `'tts'`), pipeline TTS → timeline replicando o
  comportamento do antigo `generateAudio` (casamento por `start_time`,
  `archiveClipHistory`, `end_time` por duração).
- Sidecar ai-runner com `ModelRegistry` (ref-count por papel; regra do
  compartilhamento já validada) e endpoint `/tts`.
- `StsProvider`/`StsManager` existem vazios (T0B); `config/engines.php` com
  `defaults.sts = 'chatterbox_vc'` e `sts => []`.
- Vozes canônicas com `reference_audio_path` + `capabilities.sts` (T3).
- Página Configurações com selects de engine padrão (T4) e polling/overlay de
  modelos prontos (`ModelLoadingOverlay`, rotas `models.status/switch`).
- Histórico de clip: `track_clip_histories` (`content, media_path, voice_id,
  generated_at`) consumido pelo `ClipHistoryModal`.
- ChatterboxVC (uso oficial, MIT):
  `ChatterboxVC.from_pretrained(device).generate(audio=..., target_voice_path=...)`
  → wav (`ta.save(path, wav, model.sr)`); mesmo pacote pip do Chatterbox TTS,
  checkpoint próprio (engine separada no registry: `chatterbox_vc`).

## Escopo

### 1. Sidecar — endpoint `/sts`

No `ai_runner` (mesmo padrão do `/tts`):
- `POST /sts` `{engine:"chatterbox_vc", audio_path, reference_path, out_path}`:
  `acquire('chatterbox_vc','sts')` (espera ready, timeout 600 s), gera wav em
  `out_path`, retorna `{out_path, sample_rate, duration}`. Erros estruturados 500.
- Registro da engine no módulo (`CHATTERBOX_VC` com `from_pretrained(device)` —
  device do `device_hint`); cache de pesos no mesmo `HF_HOME` da T4.

### 2. PHP — provider STS

- `app/Services/Sts/ChatterboxVcProvider.php` implementa `StsProvider`:
  `name() = 'chatterbox_vc'`; `isReady()` via `LocalModelManager->status()`;
  `convert(string $audioPath, Voice $voice): string` — exige
  `voice->reference_audio_path` (senão `VoiceMissingReferenceException`),
  chama `/sts`, devolve caminho do wav convertido.
- Registrar em `config/engines.php` (`sts.chatterbox_vc` label "Chatterbox VC")
  e no `StsManager`.
- `StsManager->engine(?string)` resolve por settings default/config, análogo ao
  `TtsManager`.

### 3. Estratégia na geração (pipeline do job)

Em `GenerateClipAudio`, após o áudio TTS pronto e antes de gravar na timeline:
- Se `strategy === 'tts_sts'`:
  1. Resolver voz: `Voice` do `voice_id`. **Sem `reference_audio_path`** →
     seguir só-TTS e registrar `warning = 'sts_indisponivel_sem_referencia'`
     (o clip é gerado normalmente; a UI já mostra o badge "STS indisponível"
     da T3 no seletor).
  2. Com referência: gravar o áudio TTS puro no histórico do clip
     (`archiveClipHistory` com o media_path TTS) **antes** de converter — o
     intermediário fica recuperável no `ClipHistoryModal`.
  3. `StsManager->engine()->convert($ttsPath, $voice)` → wav → converter p/
     mp3 128 k (ffmpeg, mesmo padrão T4) → usar como `media_path` final;
     `end_time` pela duração **do áudio convertido**.
  4. **Fallback gracioso**: exceção no passo STS (runner fora, erro de geração)
     → clip fica com o áudio TTS + `warning = 'sts_fallback'` + log; **não**
     marcar `failed` (o trabalho do TTS não se perde).
- Engine STS usada: default do usuário (`SettingsRepository::default_sts_engine`).

### 4. Configurações — estratégia de geração

- Página Configurações (T4): campo **"Estratégia de geração"** — radio
  "Apenas TTS (mais rápido)" × "TTS + STS (aplica o timbre da voz canônica após
  a geração)" salvo em `generation_strategy`; select **Engine STS padrão**
  agora populado (chatterbox_vc).
- Ao salvar `default_sts_engine` ou mudar estratégia para `tts_sts` → o
  `models.switch {role:'sts'}` existente (T4) é chamado → overlay
  "Carregando modelo {nome}, aguarde...". Entrada no editor carrega a engine
  STS default quando a estratégia do usuário for `tts_sts` (extender o fluxo
  de entrada da T4 — mesmo overlay, dois modelos possíveis).
- `ChapterController@show`: prop `generationStrategy` já disponível (T3);
  garantir `defaultStsEngine` + `modelsStatus` incluindo `chatterbox_vc`.

### 5. Ação manual "Converter com STS" (performance humana + timbre)

- Rota `POST /clips/{clip}/convert-voice` (`clips.convertVoice`): valida
  `voice_id` (voz do usuário **com** `reference_audio_path`) e `engine` opcional;
  cria `ClipGeneration` com `kind='convert'` + `voice_id` + `strategy='sts_only'`
  (campo `strategy` aceita `tts|tts_sts|sts_only`); despacha job.
- Job `ConvertClipVoiceSts` (reusar `clip_generations`): `archiveClipHistory` do
  clip atual → STS converte o `media_path` existente (qualquer áudio: importado,
  gravado, separado) → mp3 → substitui `media_path` do clip (mantém
  `start_time`; `end_time` pela nova duração; `voice_id` = voz aplicada);
  `ready` + `media_path`. Falhas → `failed` com `error` (sem fallback aqui — não
  há áudio alternativo).
- UI: no menu de contexto do clip de áudio (`ContextMenu.tsx`) e/ou painel do
  clip: **"Converter com STS (trocar timbre)"** → modal (voz com referência +
  preview do áudio atual) → polling `clips.generateAudio.status` (mesma rota,
  `kind` no payload) → `router.reload()`; entrada no histórico automaticamente.

### 6. Testes

- Feature estratégia mista com providers fake (TTS fake + STS fake): em
  `tts_sts` o `media_path` final é o do STS e o intermediário TTS está no
  histórico; voz sem referência → `warning='sts_indisponivel_sem_referencia'` e
  media TTS; STS lançando exceção → `ready` com `warning='sts_fallback'`.
- Feature `clips.convertVoice`: clip de áudio importado + voz com referência →
  media substituída, histórico com o áudio anterior; voz sem referência → 422.
- Unit `ChatterboxVcProvider` com Http::fake do runner (inclui runner fora).

## Fora de escopo

Seed-VC (GPL-3.0, processo separado — task futura) · ElevenLabs Speech-to-Speech ·
gravação no navegador por clip (MediaRecorder — futura; a ação manual já aceita
qualquer áudio importado) · ajustes finos do STS (transpose/pitch — UI futura) ·
POC comparativa ChatterboxVC × Seed-VC (decisão de roteiro, sem código).

## Critérios de aceite

- [ ] Estratégia `tts` default: comportamento idêntico ao da T4 (regressão zero).
- [ ] Estratégia `tts_sts` + voz canônica + engine TTS **Fish**: o áudio final
      na timeline tem o timbre da voz canônica (STP aplicado após a geração);
      o áudio TTS puro fica no histórico do clip.
- [ ] Trocar a estratégia nas Configurações aplica na próxima geração **sem
      recarregar o editor**; salvar engine STS dispara o load com overlay.
- [ ] Voz cloud-only (sem referência) em `tts_sts`: gera só-TTS com
      `warning` e badge "STS indisponível" no seletor (T3).
- [ ] Runner do STS fora do ar em `tts_sts`: clip fica com áudio TTS +
      `warning='sts_fallback'` (não falha o job).
- [ ] "Converter com STS" em um clip de áudio importado substitui o timbre pela
      voz escolhida e preserva o original no histórico.
- [ ] `php artisan test` + `vendor/bin/pint` verdes.

## Verificação

```bash
composer runner & php artisan queue:work &
# 1. Configurações → estratégia TTS+STS, engine TTS Fish, STS Chatterbox VC
# 2. gerar clip com voz canônica → ouvir resultado (timbre da referência)
# 3. histórico do clip (duplo clique) contém a versão só-TTS
# 4. desligar runner → gerar novamente → clip com áudio TTS + aviso
# 5. clip de áudio importado → "Converter com STS" → timbre trocado
php artisan tinker --execute="App\Models\ClipGeneration::latest()->take(3)->get()->each(fn(\$g) => print(\$g->kind.' '.\$g->strategy.' '.\$g->status.' '.(\$g->warning ?? '-').PHP_EOL));"
php artisan test --filter=Sts && vendor/bin/pint
```
