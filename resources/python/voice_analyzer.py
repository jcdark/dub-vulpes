"""Análise LOCAL de uma voz real (DSP puro — sem IA de nuvem): extrai
registro de pitch, ritmo, dinâmica e brilho do timbre e escreve uma
descrição em português pronta para o campo "Descreva como você quer a
voz" do Criar Voz (pedido do dono, 16/11/2026).

Tudo roda na CPU com librosa — rápido (~2-5 s) e sem disputar GPU com os
servidores de geração. O áudio é carregado pelo soundfile (mp3/wav/flac).

Uso:
    python voice_analyzer.py --input voz.mp3 --out analysis.json
"""

import argparse
import json
import sys


def classify_f0(f0: float) -> str:
    """Registro do pitch mediano com dica de gênero típica nos extremos —
    o intervalo intermediário fica neutro de propósito (DSP não determina
    gênero, só registra a faixa em que a voz se situa)."""
    if f0 < 120:
        return "muito grave (voz tipicamente masculina)"
    if f0 < 150:
        return "grave (voz tipicamente masculina)"
    if f0 < 180:
        return "médio-grave"
    if f0 < 220:
        return "médio-agudo (voz tipicamente feminina)"
    return "aguda (voz tipicamente feminina)"


def classify_speech_ratio(ratio: float) -> str:
    """Razão entre tempo falado e total — proxy de ritmo/pausas."""
    if ratio >= 0.85:
        return "fala contínua e encadeada"
    if ratio >= 0.65:
        return "ritmo fluido, com pausas naturais"
    if ratio >= 0.45:
        return "ritmo pausado, com pausas frequentes"
    return "ritmo muito pausado, com longas pausas"


def classify_dynamics(rms_db_std: float) -> str:
    """Desvio padrão da energia (dB) — proxy de expressividade/entonação."""
    if rms_db_std < 2.5:
        return "entonação bastante uniforme"
    if rms_db_std < 4.5:
        return "entonação moderada"
    return "entonação expressiva"


def classify_brightness(centroid_hz: float) -> str:
    """Centroide espectral mediano — proxy do brilho do timbre."""
    if centroid_hz < 1100:
        return "timbre escuro"
    if centroid_hz < 1900:
        return "timbre neutro"
    return "timbre brilhante"


def analyze(path: str) -> dict:
    import librosa
    import numpy as np

    y, sr = librosa.load(path, sr=16000, mono=True)
    duration_s = round(len(y) / sr, 2)
    if duration_s < 2.0:
        raise ValueError("O áudio tem menos de 2 segundos — use um clipe com fala (5–60 s).")

    # Pitch (F0) via pyin — a mediana dos quadros sonoros define o registro
    f0, voiced_flag, _ = librosa.pyin(y, fmin=60, fmax=400, sr=sr, frame_length=2048)
    voiced = f0[~np.isnan(f0)]
    if voiced.size == 0:
        raise ValueError("Não consegui extrair o pitch — o clipe tem fala clara?")
    f0_median = float(np.median(voiced))
    speech_ratio = float(np.mean(voiced_flag))

    # Dinâmica: energia em dB dos quadros com som (cortando o silêncio)
    rms_db = librosa.amplitude_to_db(librosa.feature.rms(y=y) + 1e-10, ref=np.max)
    audible = rms_db[rms_db > -60.0]
    rms_db_std = float(np.std(audible)) if audible.size > 0 else 0.0

    # Brilho: centroide espectral mediano
    centroid = librosa.feature.spectral_centroid(y=y, sr=sr)
    centroid_hz = float(np.median(centroid))

    description = (
        f"Voz de registro {classify_f0(f0_median)}, "
        f"{classify_brightness(centroid_hz)}, "
        f"{classify_speech_ratio(speech_ratio)} e "
        f"{classify_dynamics(rms_db_std)}."
    )
    if duration_s < 10.0:
        description += f" (Análise baseada em um clipe curto — {duration_s:.0f}s; quanto mais fala, mais fiel a descrição.)"

    return {
        "description": description,
        "features": {
            "f0_median_hz": round(f0_median, 1),
            "speech_ratio": round(speech_ratio, 3),
            "rms_db_std": round(rms_db_std, 2),
            "spectral_centroid_hz": round(centroid_hz, 1),
            "duration_s": duration_s,
        },
    }


def main() -> None:
    # Força UTF-8 no stdout/stderr: o console Windows usa cp1252 e as
    # mensagens com acento chegariam trocadas ao PHP
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stderr.reconfigure(encoding="utf-8")

    parser = argparse.ArgumentParser(description="Análise local de voz real (DSP) → descrição")
    parser.add_argument("--input", required=True, help="arquivo de áudio (mp3/wav/flac)")
    parser.add_argument("--out", default="analysis.json", help="caminho do JSON de saída")
    args = parser.parse_args()

    try:
        payload = analyze(args.input)
    except Exception as exc:  # noqa: BLE001
        # Erro textual no stderr: o controller mostra na mensagem ao usuário
        print(f"ERRO: {exc}", file=sys.stderr)
        sys.exit(1)

    with open(args.out, "w", encoding="utf-8") as fh:
        json.dump(payload, fh, ensure_ascii=False, indent=2)

    print(f"OK: {payload['description']}")


if __name__ == "__main__":
    main()
