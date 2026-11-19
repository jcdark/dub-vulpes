"""Medidor de semelhança de vozes do Voice Lab ("Modificação de Voz",
pedido do dono, 18/11/2026): compara o áudio ORIGINAL com cada versão
GERADA pela conversão de timbre e devolve um índice 0–1 (cosseno entre
embeddings de falante) — proxy perceptual para o usuário calibrar os knobs
de similaridade e distanciar a voz derivada do timbre original (vozes sem
direitos autorais para dublagem).

Modelo: ECAPA-TDNN (speechbrain/spkrec-ecapa-voxceleb) na CPU — não
disputa VRAM com os servidores de geração. O checkpoint (~85 MB) é baixado
do Hugging Face na primeira execução para FISHDUB_SPEECHBRAIN_HOME. Roda
com o python da venv do seed-vc (que já tem torch + librosa).

Uso:
    python voice_similarity.py --a original.mp3 --b gerada.mp3 --out sim.json

Saída: {"similarity": 0.3742}. Qualquer falha imprime "ERRO: ..." no
stderr e sai com status 1 — o PHP registra e entrega a geração sem métrica.
"""

import argparse
import json
import os
import re
import shutil
import sys
from pathlib import Path

# Teto por áudio (segundos) — ECAPA acumula estatísticas do trecho todo;
# clipe muito longo só deixaria a CPU lenta sem ganho de precisão
MAX_SECONDS = 300


def _load_audio(path: str):
    import librosa

    y, sr = librosa.load(path, sr=16000, mono=True)
    if len(y) < sr // 2:
        raise ValueError(
            f"O áudio {os.path.basename(path)} é curto demais para medir semelhança."
        )
    if len(y) > sr * MAX_SECONDS:
        y = y[: sr * MAX_SECONDS]

    return y


def _embed(model, waveform) -> "np.ndarray":  # noqa: F821 — numpy chega via librosa
    import torch

    with torch.no_grad():
        embedding = model.encode_batch(
            torch.tensor(waveform, dtype=torch.float32).unsqueeze(0)
        )

    return embedding.squeeze().cpu().numpy()


REPO_ID = "speechbrain/spkrec-ecapa-voxceleb"

# Arquivos que o hyperparams.yaml do ECAPA carrega (pretrainer.loadables)
# + o próprio hyperparams.yaml
MODEL_FILES = (
    "hyperparams.yaml",
    "embedding_model.ckpt",
    "mean_var_norm_emb.ckpt",
    "classifier.ckpt",
    "label_encoder.txt",
)


def _hf_snapshot_dir() -> Path | None:
    """Snapshot do modelo no cache padrão do HF (layout estável do hub)."""
    hf_home = os.environ.get("HF_HOME") or os.path.join(
        os.path.expanduser("~"), ".cache", "huggingface"
    )
    snapshots = (
        Path(hf_home)
        / "hub"
        / ("models--" + REPO_ID.replace("/", "--"))
        / "snapshots"
    )
    if not snapshots.is_dir():
        return None
    for snapshot in sorted(snapshots.iterdir()):
        if (snapshot / "embedding_model.ckpt").is_file():
            return snapshot

    return None


def _download_model_file(name: str, destination: Path) -> None:
    """Download direto (HTTPS resolve do HF) — sem huggingface_hub/symlink."""
    import urllib.request

    url = f"https://huggingface.co/{REPO_ID}/resolve/main/{name}"
    urllib.request.urlretrieve(url, destination)  # noqa: S310 — URL fixa do projeto


def _ensure_model_files(savedir: Path) -> None:
    """Garante os arquivos do modelo no savedir SEM symlink. O from_hparams
    do speechbrain não propaga local_strategy ao pretrainer — o collect_files
    dele tenta SYMLINK do cache do HF e quebra no Windows sem privilégio
    (WinError 1314). Reusamos o snapshot já presente no cache (se houver) e
    baixamos o que faltar direto do resolve do HF; com o savedir completo, o
    collect_files não busca nada e o load é puramente local."""
    missing = [name for name in MODEL_FILES if not (savedir / name).is_file()]

    if missing:
        snapshot = _hf_snapshot_dir()
        if snapshot is not None:
            for name in list(missing):
                source = snapshot / name
                if source.is_file():
                    shutil.copy2(source, savedir / name)
                    missing.remove(name)

    for name in missing:
        _download_model_file(name, savedir / name)

    # O yaml do ECAPA embute "pretrained_path: speechbrain/spkrec-..." — o
    # collect_files então trata os loadables como fonte HF, cujo fetch SEMPRE
    # "checa atualizações" e recria o link via SYMLINK (quebra no Windows sem
    # privilégio). Apontamos o pretrained_path do yaml LOCAL para o próprio
    # savedir: os caminhos viram idênticos e o fetch devolve o arquivo sem
    # link e sem rede.
    hyperparams = savedir / "hyperparams.yaml"
    if hyperparams.is_file():
        text = hyperparams.read_text(encoding="utf-8")
        patched = re.sub(
            r"pretrained_path:\s*\S+",
            f"pretrained_path: {savedir.as_posix()}",
            text,
        )
        if patched != text:
            hyperparams.write_text(patched, encoding="utf-8")


def compare(path_a: str, path_b: str) -> float:
    import numpy as np
    from speechbrain.inference.speaker import EncoderClassifier
    from speechbrain.utils.fetching import LocalStrategy

    home = os.environ.get("FISHDUB_SPEECHBRAIN_HOME")
    savedir = (
        home
        if home
        else os.path.join(os.path.dirname(os.path.abspath(__file__)), ".speechbrain")
    )
    os.makedirs(savedir, exist_ok=True)
    _ensure_model_files(Path(savedir))

    # O from_hparams do speechbrain NÃO propaga local_strategy ao pretrainer —
    # o default de collect_files é SYMLINK (WinError 1314 no Windows sem
    # privilégio). Trocamos o default do método para COPY neste processo
    # (o CLI é o único usuário dele aqui).
    from speechbrain.utils.parameter_transfer import Pretrainer

    collect_files = Pretrainer.collect_files
    defaults = list(collect_files.__defaults__ or ())
    defaults[defaults.index(LocalStrategy.SYMLINK)] = LocalStrategy.COPY
    collect_files.__defaults__ = tuple(defaults)

    model = EncoderClassifier.from_hparams(
        # Fonte LOCAL (= savedir): o fetch do speechbrain com fonte HF checa
        # atualizações (allow_updates default True) e SEMPRE recria o link
        # via SYMLINK — quebra no Windows sem privilégio. Fonte local com
        # caminhos idênticos é devolvida sem link nem rede.
        source=str(savedir),
        savedir=savedir,
        run_opts={"device": "cpu"},
        local_strategy=LocalStrategy.COPY,
    )

    embedding_a = _embed(model, _load_audio(path_a))
    embedding_b = _embed(model, _load_audio(path_b))

    similarity = float(
        np.dot(embedding_a, embedding_b)
        / (np.linalg.norm(embedding_a) * np.linalg.norm(embedding_b) + 1e-10)
    )

    # Vozes humanas ficam quase sempre em [0, 1]; clamp por segurança
    return max(0.0, min(1.0, similarity))


def main() -> None:
    parser = argparse.ArgumentParser(
        description="Semelhança (0–1) entre dois áudios de voz via ECAPA-TDNN."
    )
    parser.add_argument("--a", required=True, help="áudio A (ex.: original)")
    parser.add_argument("--b", required=True, help="áudio B (ex.: versão gerada)")
    parser.add_argument("--out", required=True, help="arquivo JSON de saída")
    args = parser.parse_args()

    try:
        similarity = compare(args.a, args.b)
    except Exception as exc:  # noqa: BLE001 — o PHP registra e segue sem métrica
        print(f"ERRO: {exc}", file=sys.stderr)
        sys.exit(1)

    with open(args.out, "w", encoding="utf-8") as handle:
        json.dump({"similarity": round(similarity, 4)}, handle)


if __name__ == "__main__":
    main()
