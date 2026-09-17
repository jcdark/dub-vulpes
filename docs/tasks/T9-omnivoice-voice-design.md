# Task T9 — OmniVoice: Voice Design (aba Criar Voz)

> **Depende de:** T8 (sidecar omnivoice na porta 8767) · **Item do pedido:** OmniVoice em todos os pontos do sistema · **Tamanho:** M
>
> **Atualização (09/09/2026):** o endpoint `/voice-design` já saiu no sidecar
   da T8 (mesmo modelo serve clonagem e design). O que falta nesta task é o
   wiring: dispatch por engine no PHP e a opção na UI.
>
> **Atualização (17/09/2026, pós-implementação):** wiring concluído.
> `designWithQwen3` generalizado para `designWithLocalTts($validated, $engine)`
> (manager apontado ao sidecar 8767 quando a engine é omnivoice); `designEngines`
> expõe `omnivoice: true`; painel + locale `engine_omnivoice` nos 5 idiomas
> (o texto `no_cloud_keys` deixou de citar só o Qwen3 — agora são 2 engines
> locais). De brinde, corrigida lacuna pré-existente de hermeticidade no
> `StsStrategyTest`: o fake cobria só `/sts`, e as chamadas de residência/carga
> (`/healthz`, `/models/load|unload|status`) escapavam para a rede real — os
> testes só passavam com o runner no ar (helper `fakeRunner()` agora stuba
> tudo; o caso de fallback passava pelo motivo errado e levava 5,6s de rede).

## Objetivo

Expor o modo **voice design por atributos** do OmniVoice (instruct: gênero,
idade, pitch, sotaque, estilo — `model.generate(text=..., instruct=...)`) na
aba **"Criar Voz"**, junto a Fish/ElevenLabs/Qwen3, reusando o endpoint
`/voice-design` e o loop de candidatas existente. Decisão do dono (09/09/2026):
o design entra no escopo do OmniVoice.

## Contexto do projeto (estado atual — verificado 09/09/2026)

- `resources/python/ai_runner/main.py` `/voice-design` (~L294-333): payload
  `{text, instruct, language, out_path}` **sem campo engine** — carga sob
  demanda do `qwen3_design` (`registry.acquire` + release + `empty_cache` no
  `finally`).
- `resources/python/omnivoice_server.py` (T8): já expõe `/voice-design`
  (`model.generate(text, instruct=...)`, mesmo modelo residente do `/tts`).
- `app/Http/Controllers/VoiceController.php`:
  - `designEngines` (~L82-91): flags `{fish, elevenlabs, qwen3}`.
  - `design` (~L604-608): `match ($engine)` com branches
    fish/elevenlabs/qwen3; `designWithQwen3` (~L669-709) faz o loop de
    candidatas via `LocalModelManager::voiceDesign([...])`.
- `app/Services/LocalModelManager.php` `voiceDesign()` (~L171-174): POST
  `/voice-design` com payload fixo.
- `resources/js/Components/VoiceDesignPanel.tsx`: union fechada
  `DesignEngines {fish, elevenlabs, qwen3}` (~L14-18) + `ENGINE_OPTIONS`
  (~L33-37); usado por `CreateVoiceModal` (página Vozes) e
  `Editor/ReferenceVoiceModal` (aba Criar Voz do editor).
- Locales: `voice_design.engine_fish/engine_elevenlabs/engine_qwen3`
  (pt/en).
- `tests/Feature/VoiceDesignTest.php`: engine desconhecida → 422; caso
  qwen3 via runner faked (template para o caso omnivoice).

## Escopo

### 1. (Já implementado na T8)

- O sidecar omnivoice já atende `/voice-design` com o modelo residente —
  sem trabalho adicional de Python nesta task. O `/voice-design` do
  ai-runner (qwen3) permanece inalterado.

### 2. PHP

- `LocalModelManager::voiceDesign()`: para a engine omnivoice, o POST vai ao
  sidecar 8767 — manager com `baseUrl` `fishdub.omnivoice_url` (mesmo
  padrão do `OmnivoiceProvider::manager()`).
- `VoiceController::designEngines` += `'omnivoice' => true`.
- `VoiceController::design`: branch `omnivoice` no `match` — mesmo loop de
  candidatas do qwen3 (generalizar `designWithQwen3` recebendo a engine +
  manager; preferir generalizar).

### 3. Frontend

- `VoiceDesignPanel.tsx`: `DesignEngines` += `omnivoice`;
  `ENGINE_OPTIONS` += entrada com i18n `voice_design.engine_omnivoice`.
- Locales pt/en: `voice_design.engine_omnivoice` ("OmniVoice (local)").

### 4. Testes

- `VoiceDesignTest`: caso `omnivoice` via runner faked — asserta POST
  `/voice-design` com `engine = omnivoice` e normalização das candidatas
  (padrão do caso qwen3); engine desconhecida continua 422.

## Fora de escopo

Refinamento dos prompts de instruct por idioma · catálogo de vozes prontas ·
campos extras de atributos na UI (o campo de descrição livre já existe) ·
cache de prompt de design.

## Critérios de aceite

- [x] Aba "Criar Voz" (página Vozes e modal do editor) oferece OmniVoice.
- [ ] Descrever atributos gera candidatas audíveis; adotar uma candidata
      cria voz com reference no mesmo fluxo do qwen3. *(coberto por teste
      com runner faked; o fluxo manual no navegador fica para validação
      do dono com o sidecar no ar)*
- [x] Sem chaves cloud o design local funciona (OmniVoice/Qwen3).
- [x] `php artisan test` + `vendor/bin/pint` + `npm run build` verdes.
      *(204 passed em 17/09/2026)*

## Verificação

```bash
# navegador: Vozes → Criar Voz → engine OmniVoice → descrição ("mulher jovem,
# voz suave, sotaque brasileiro") → gerar candidatas → adotar → gerar áudio
# com a nova voz no editor (fluxo completo da T8 com a voz criada aqui)
php artisan test --filter="VoiceDesign|EditorVoicesEngines" && vendor/bin/pint
npm run build
```
