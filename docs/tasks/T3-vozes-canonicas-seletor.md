# Task T3 — Vozes canônicas e seletor de voz clonada por modelo

> **Depende de:** T0B (bindings + settings) — paralela com T1/T2 · **Item do pedido:** #4 · **Fase do roteiro:** §6 (arquitetura de vozes unificadas)

## Objetivo

Implementar a **voz canônica + bindings** do roteiro: a identidade da voz vive no
fishDub (clipe de referência de 10–30 s + texto de exemplo), funciona
imediatamente com engines locais (que chegam na T4/T5) e é habilitável em
provedores cloud com 1 clique. Reformular os seletores de voz do editor para
listar as vozes canônicas do usuário com badges de disponibilidade por
engine/estratégia — resolvendo a incompatibilidade "cada modelo tem um formato
de voz diferente".

## Contexto do projeto (estado atual)

- `voices`: `user_id, name, reference_audio_path (NULLABLE), fish_audio_voice_id
  (nullable), example_text, audio_example_text, avatar, description (T0A)`.
  `voice_bindings` existe (T0B) com seed `fish` das vozes legadas.
- **Voz hoje = espelho do Fish Audio**: `ChooseVoiceModal` só lista catálogo Fish
  (`voices.search`); `confirmVoice` faz `POST voices.adopt` (cria Voice local por
  `user_id + fish_audio_voice_id`) e grava `voice_id/avatar` na track
  (`Editor.tsx` ~1236–1295); o `GenerateAudioModal` lista `speakers` = vozes
  vinculadas às faixas de áudio (~1326–1347) e o controller aborta 422 se a voz
  não tem `fish_audio_voice_id`.
- `CloneVoiceModal` (`resources/js/Components/`): upload de 1–20 áudios →
  `POST voices.clone` → `FishAudioApi::createModel` (multipart, `voices` files) —
  clona **na nuvem Fish** e não cria Voice local.
- `VoiceController`: `sample` (proxy de amostra — hosts `*.fish.audio`),
  `downloadSample` (~83–118), `adopt` (~261–300, grava description).
- `TrackClip.voice_id` grava o locutor do clip; histórico em
  `track_clip_histories` com `voice_id`.
- Engine default por usuário existe via `SettingsRepository` (T0B) e o Editor
  já recebe `engines` (com `kind` e `configured`) + defaults como props, além
  do dropdown "Motor de voz" (T0B §7).

## Escopo

### 1. Backend — criação de voz local (canônica)

- Rota `POST /voices/local` (`voices.storeLocal`) → `VoiceController@storeLocal`:
  valida `name` (string max 100), `reference_audio` (arquivo de áudio, validar
  por extensão+mime como o projeto faz: `mimes:mp3,wav,flac,ogg,m4a` e
  `max:30720`), `example_text` nullable string, `description` nullable.
- Duração via ffprobe (reusar `probeAudioDuration` do `TrackController` — extrair
  para `app/Services/AudioProbe.php` shared e usar nos dois lugares): rejeitar < 5 s
  e > 60 s (422 com dica "envie um clipe limpo de 10 a 30 segundos").
- Armazenar em `voices/{voiceId}/reference-{uniqid()}.{ext}` (disco `public`);
  criar `Voice` com `reference_audio_path` + `example_text` + `description`;
  retornar o model (com `avatar_url`).
- `Voice` ganha helpers de disponibilidade:
  ```php
  public function supportsTts(string $engine): bool  // fish => binding('fish')?; chatterbox/fishspeech => reference_audio_path != null
  public function supportsSts(): bool                // reference_audio_path != null
  ```
  e um accessor `capabilities` (para props): `['fish' => bool, 'local' => bool, 'sts' => bool, 'fish_voice_id' => ?string]`.

### 2. Backend — habilitar voz canônica num provedor cloud (1 clique)

- Rota `POST /voices/{voice}/enable-fish` (`voices.enableFish`):
  usa o `reference_audio_path` (arquivo local) no mesmo multipart do
  `FishAudioApi::createModel` (reusar o fluxo do `voices.clone`) com
  `texts[] = example_text` quando existir; guarda o id retornado em
  `voice_bindings` (`provider='fish'`, `provider_voice_id`, `status='ready'`) E
  retroalimenta a coluna legada `fish_audio_voice_id` (compatibilidade com o
  generateAudio atual até a T4); resposta com o binding criado. Falha da API →
  binding `status='error'` + metadata com mensagem + 502.
- `VoiceController@adopt` (catálogo Fish): além do `updateOrCreate` atual, se a
  voz local não tiver `reference_audio_path`, **baixar a amostra** do catálogo
  (mesma lógica host-safe do `downloadSample`) para
  `voices/{id}/reference-from-catalog.{ext}` e preencher
  `reference_audio_path` — a voz adotada vira portável para STS/engines locais.
  Se a amostra não existir/falhar, seguir sem referência (badge "exclusiva Fish").
- `voices.mine` / props do Editor: incluir `capabilities` em cada voz retornada.

### 3. Frontend — página Vozes

`resources/js/Pages/Voices/Index.tsx` + novos componentes:
- Botão **"Nova voz local"** → `LocalVoiceModal` (novo): nome, upload do clipe
  (hint "10 a 30 s, sem ruído, uma única voz"), `example_text` opcional ("o que
  é dito no clipe — melhora a clonagem em motores locais"), descrição; submit
  `voices.storeLocal` com barra de upload; erros de duração exibidos inline.
- Nova aba/seção **"Minhas vozes"** ao lado do catálogo Fish: cards das vozes do
  usuário com avatar, badges `Fish ✓/—` (binding pronto), `Local ✓/—`
  (reference_audio_path), `STS ✓/—`, e ações: **"Habilitar no Fish Audio"**
  (chama `voices.enableFish`, spinner + resultado), editar (nome/descrição/
  example_text — `voices.update` já existe como proxy Fish; para vozes locais
  criar `PATCH /voices/{voice}` local antes do proxy quando a voz não tem
  binding), excluir (local: remove arquivos + model; com binding: também
  pergunta se remove o modelo remoto — reusar `voices.destroy`).
- `VoiceCard` existente permanece para o catálogo Fish.

### 4. Frontend — seletores do editor

- `ChooseVoiceModal` (vincular locutor à faixa): duas abas —
  **"Minhas vozes"** (lista com badges; selecionar grava `tracks.voice_id` como
  hoje via `confirmVoice`) e **"Catálogo Fish"** (fluxo atual de busca/adopt).
  Vozes sem `fish` e sem `reference_audio_path` (raras) aparecem desabilitadas
  com tooltip "sem referência de voz".
- `GenerateAudioModal` (escolher locutor do clip): lista passa a ser **todas as
  vozes do usuário** (props `voices` com `capabilities`), agrupadas: "Vinculadas
  às faixas" primeiro (speakers atuais) e "Outras vozes" depois; filtra/ordena
  por disponibilidade na **engine selecionada no dropdown** (dropdown "Motor
  de voz" com badge Nuvem/Local e conexão inline de chave já existem da
  T0B §7): voz sem suporte à engine aparece com badge específico — "Habilitar no
  Fish Audio" inline (chama `voices.enableFish` e prossegue a geração) para o
  caso fish; "STS indisponível" quando a estratégia do usuário for `tts_sts`
  (prop `generationStrategy` já disponível; funcional na T5) e a voz não tiver
  `reference_audio_path` — selecionável, mas com aviso de que sairá só-TTS.
- `ChapterController@show`: garantir props `voices` (todas do usuário, com
  `capabilities`) e `generationStrategy` (do `SettingsRepository`).

### 5. Testes

- Feature `voices.storeLocal`: cria voz com reference (usar Storage::fake +
  fixture wav de ~12 s gerada por teste com ffmpeg skip se ausente — ou mock do
  `AudioProbe`); rejeita clipe curto.
- Feature `voices.enableFish`: Http::fake do Fish `POST /model` → cria binding,
  replica em `fish_audio_voice_id`; erro da API → binding `error` + 502.
- Feature `adopt` com amostra: Http::fake do sample → baixa reference e marca
  `sts => true` nas capabilities.
- Unit `supportsTts/supportsSts` da matriz: fish-binding / reference / nenhum.

## Fora de escopo

Gravação no navegador (MediaRecorder) · aba "Catálogo ElevenLabs" no
`ChooseVoiceModal` (vozes ElevenLabs já são importáveis via T0B §6 e aparecem
em "Minhas vozes") · consumo da reference por engines locais (T4/T5) ·
paginação/perf do catálogo · migrar o generateAudio para job (T4).

## Critérios de aceite

- [ ] Criar voz local por upload (12 s wav) → aparece em "Minhas vozes" com
      badges `Local ✓ STS ✓ Fish —`.
- [ ] "Habilitar no Fish Audio" na voz local → binding criado (e
      `fish_audio_voice_id` preenchido) → gerar áudio do clip com ela funciona
      no fluxo atual (sem 422).
- [ ] Adopt de voz do catálogo baixa a amostra → voz fica com `Fish ✓ STS ✓`.
- [ ] `GenerateAudioModal` lista todas as vozes do usuário com
      disponibilidade/badges corretas; geração Fish com voz sem binding mostra a
      ação inline em vez de 422 seco.
- [ ] Vincular voz canônica à faixa (`tracks.voice_id`) segue funcionando igual.
- [ ] `php artisan test` + `vendor/bin/pint` verdes.

## Verificação

```bash
php artisan test --filter=Voice
# no app: Vozes → "Nova voz local" (upload 10–30s) → "Habilitar no Fish Audio"
# Editor → gerar áudio de um clip escolhendo essa voz (engine fish)
php artisan tinker --execute="App\Models\Voice::with('bindings')->get()->each(fn(\$v) => print(\$v->name.' => '.json_encode(\$v->capabilities)));"
```
