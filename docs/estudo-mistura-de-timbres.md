# Estudo — Mistura de dois timbres em uma terceira voz (voz A + voz B → voz C)

**Contexto:** pedido do dono (18/11/2026) durante o planejamento da tela
"Modificação de Voz" (Voice Lab). Os motores atuais (Seed-VC V2, Chatterbox
VC) transformam um áudio para o timbre de UMA voz de referência e a
"distância" do original é controlada pelos knobs de similaridade
(`similarity_cfg_rate` / `inference_cfg_rate`) — mas não há controle
nativo para **misturar dois timbres** e gerar um terceiro. O objetivo é
criar timbres novos (não idênticos a nenhuma voz de referência) para
dublagens sem problemas de direitos autorais.

## Conclusão executiva

1. **Já funciona hoje, sem motor novo:** a tela Modificação de Voz traz o
   modo experimental **"Mistura de duas vozes"** — concatenação proporcional
   dos áudios das duas vozes de referência via ffmpeg (A com X%, B com o
   resto) e uso da referência composta na conversão. Os encoders de timbre
   derivam um embedding médio → terceira voz aproximada, com proporção
   controlável. Custo zero de VRAM extra, zero treinamento.
2. **Melhor candidato a motor dedicado (futuro): OpenVoice V2** — o *tone
   color converter* tem o parâmetro **`tau`**, que interpola o embedding do
   falante de origem com o da referência: mistura verdadeira e contínua
   A+B=C. Checkpoint ~131 MB, ~1 GB VRAM, licença MIT.
3. Comerciais (Kits.ai Voice Blender, Audimee, ACE Studio, Vocoflex) fazem
   exatamente isso, mas em nuvem/assinatura — descartados para o fishDub
   (que roda 100% local).

## Opções avaliadas

### Open source locais

| Opção | Como mistura | Prós | Contras |
|---|---|---|---|
| **OpenVoice V2** (MyShell/MIT, [repo](https://github.com/myshell-ai/openvoice)) | `tone_color_converter.convert(..., tau=X)` interpola embedding origem×referência — **mistura real no espaço do timbre** | Mistura contínua 0–100%; leve (~131 MB, ~1 GB VRAM); multi-idioma | Qualidade inferior a Seed-VC V2/Chatterbox; TTS base é MeloTTS (VC de áudio real precisa do fluxo de conversão de tom sobre o áudio original) |
| **kNN-VC** ([bshall/knn-vc](https://github.com/bshall/knn-vc)) | Conversão por k-vizinhos mais próximos em features WavLM; **interpolação** juntando conjuntos de referência dos dois falantes ou média de features ([El Hajal 2025 formaliza o parâmetro de interpolação linear](https://hal.science/)) | Zero-shot, sem treino; interpolação formalizada | Qualidade de fala mais "abafada"; pipeline separado |
| **so-vits-svc** ([svc-develop-team](https://github.com/svc-develop-team/so-vits-svc)) | Interpolação de embeddings de falante treinados | Mistura suave no espaço latente | **Exige treinar um modelo por voz** — inviável para biblioteca dinâmica |
| **RVC** ([RVC-Project](https://github.com/RVC-Project/Retrieval-based-Voice-Conversion-WebUI)) | Misturar as **saídas** de dois modelos com pesos (soma de waveforms) | Fácil de hackear | Artefatos de fase/máscara; não é mistura de timbre de verdade — e o fishDub não usa RVC hoje |

### Comerciais/nuvem (descartados, mas confirmação de que a demanda existe)

- **Kits.ai Voice Blender** — mistura dois modelos de voz por percentual.
- **Audimee Mixed Voices** — combina até 4 vozes.
- **ACE Studio Voice Blending** — mistura com balanço de timbre ajustável.
- **Vocoflex (Dreamtonics)** — morphing de voz em tempo real (plugin DAW).

### O truque da referência composta (implementado na tela)

Os encoders de timbre (Seed-VC V2 e Chatterbox/S3Gen) resumem a voz de
referência em **um embedding médio do áudio inteiro**. Logo, uma referência
composta por **emenda proporcional** dos dois áudios produz um embedding
entre os dois falantes:

```
ref(C) = [ A 0..tA ][ B 0..tB ]   com tA/tB proporcionais ao % escolhido
```

- Implementação: `VoiceLabController::buildMixReference()` (ffmpeg
  `atrim`/`concat`, 44,1 kHz mono s16 — espelha o `renderReference` do
  `ReferenceVoiceController`).
- A proporção no **tempo** controla o peso de cada falante (frames iguais
  no x-vector); mistura de **amplitude** (soma dos waveforms) foi
  descartada — falas sobrepostas criam artefatos que sujam o embedding.
- Limitações: é uma aproximação (o embedding não é linear no tempo e o
  estilo/prosódia sai da mistura também); a qualidade depende dos clipes
  de referência. Experimente proporções 30/70, 50/50, 70/30 e ouça o
  medidor de semelhança contra o original.

## Recomendação de roadmap

1. **Curto prazo (feito):** referência composta na tela Modificação de Voz.
2. **Médio prazo:** motor **OpenVoice V2** como engine adicional de STS
   (`config/engines.php` → `sts.openvoice_vc`, provider próprio seguindo o
   contrato `StsProvider`, sidecar na porta 8767 ao lado do OmniVoice),
   expondo `tau` como knob do `param_schema` — a UI de calibração e o Voice
   Lab já atendem engines novas automaticamente. Assim a mistura vira um
   knob nativo de verdade (A = áudio de origem, B = referência, tau =
   proporção), sem depender da emenda de áudio.
3. **Longo prazo (opcional):** avaliar kNN-VC para interpolação com
   bibliotecas grandes de referências.

## Referências

- OpenVoice — [GitHub](https://github.com/myshell-ai/openvoice) · [paper (arXiv 2312.01479)](https://arxiv.org/html/2312.01479v2) · [requisitos/VRAM](https://nexgpu.net/en/models/openvoice)
- kNN-VC — [GitHub](https://github.com/bshall/knn-vc) · [demo](https://bshall.github.io/knn-vc/) · [interpolação linear (El Hajal, 2025)](https://hal.science/)
- so-vits-svc — [GitHub](https://github.com/svc-develop-team/so-vits-svc)
- RVC — [GitHub](https://github.com/RVC-Project/Retrieval-based-Voice-Conversion-WebUI)
