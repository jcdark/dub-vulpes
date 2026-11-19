"""Política de GPU compartilhada pelos sidecars planos do fishDub
(omnivoice_server, seed_vc_server, audio-split). O ai-runner tem a própria
cópia embutida (main.py) por viver em subpasta isolada.

Fonte de verdade: storage/app/gpu-policy.json, escrito pela aba
Configurações → Hardware ({"primary_gpu": null|"0"|"1"|...}); null =
automático. Uma ÚNICA GPU é a principal incondicionalmente (centro da
aplicação); com 2+, a de maior VRAM entre as que o build do torch suporta
(sm_xx no get_arch_list) — um 'cuda' genérico cai na GPU 0 mesmo quando o
wheel não tem kernels para ela. Sidecars leem a policy no boot: trocar a
GPU na UI vale no próximo boot do sidecar.
"""

import json
import os


def read_policy() -> dict:
    path = os.environ.get("FISHDUB_GPU_POLICY", "")
    if not path or not os.path.exists(path):
        return {}
    try:
        with open(path, "r", encoding="utf-8") as handle:
            return json.load(handle)
    except Exception:  # noqa: BLE001
        return {}


def _arch_supported(major: int, minor: int, archs: set) -> bool:
    """O build do torch tem kernels que rodem nesta placa? Binários (sm_XY)
    valem dentro do MESMO major com minor igual ou menor (sm_86 roda em
    sm_89 — compatibilidade de binário CUDA); PTX (compute_XY) faz JIT em
    qualquer device de capacidade igual ou superior. O check literal
    sm_XY in archs marcava a 4060 Ti (sm_89) como não suportada em wheels
    que só listam sm_80/86/90 — jogando para CPU uma GPU perfeitamente
    utilizável."""
    for arch in archs:
        try:
            if arch.startswith("sm_"):
                num = int(arch[3:])
                if num // 10 == major and num % 10 <= minor:
                    return True
            elif arch.startswith("compute_") and int(arch[8:]) <= major * 10 + minor:
                return True
        except ValueError:
            continue
    return False


def list_gpus() -> list:
    """GPUs visíveis: índice, nome, VRAM total/livre (MB) e suporte do
    build do torch à arquitetura delas."""
    try:
        import torch
        if not torch.cuda.is_available():
            return []
        archs = set(torch.cuda.get_arch_list())
        gpus = []
        for index in range(torch.cuda.device_count()):
            major, _minor = torch.cuda.get_device_capability(index)
            free, total = torch.cuda.mem_get_info(index)
            gpus.append({
                "index": index,
                "name": torch.cuda.get_device_name(index),
                "total_mb": round(total / (1024 * 1024)),
                "free_mb": round(free / (1024 * 1024)),
                "supported": _arch_supported(major, _minor, archs),
            })
        return gpus
    except Exception:  # noqa: BLE001
        return []


def primary_index() -> int | None:
    gpus = list_gpus()
    if not gpus:
        return None
    if len(gpus) == 1:
        return gpus[0]["index"] if gpus[0]["supported"] else None
    supported = [g for g in gpus if g["supported"]]
    if not supported:
        return None
    policy = read_policy()
    # Casa pelo NOME primeiro: a ordem do nvidia-smi (UI) pode divergir da
    # ordem de enumeração do torch (FASTEST_FIRST); índice = fallback.
    wanted_name = str(policy.get("primary_gpu_name") or "").strip().lower()
    if wanted_name:
        for gpu in supported:
            if gpu["name"].strip().lower() == wanted_name:
                return gpu["index"]
    wanted = policy.get("primary_gpu")
    if wanted is not None:
        try:
            index = int(wanted)
        except (TypeError, ValueError):
            index = None
        if index is not None and any(g["index"] == index and g["supported"] for g in gpus):
            return index
    return max(supported, key=lambda g: g["total_mb"])["index"]


def primary_device() -> str:
    """'cuda:N' da GPU principal (GPU única → ela, direto) ou 'cpu'."""
    index = primary_index()
    return "cpu" if index is None else f"cuda:{index}"


def pick_device(engine: str, estimate_mb: int = 3000) -> str:
    """Device para um componente com estimativa de VRAM (port do pick_device
    do ai-runner — usado pelo modo --separate-vocals/--transcribe do
    audio-split e pelo fallback de placa do ComfyUI): a PRINCIPAL quando
    comporta a estimativa; senão a primeira de apoio compatível; senão a de
    maior espaço livre (rede de segurança — a estimativa pode ser
    conservadora). Nunca devolve 'cpu' silenciosamente quando há GPU (melhor
    o erro estourar)."""
    gpus = [g for g in list_gpus() if g["supported"]]
    if not gpus:
        return "cpu"

    primary = primary_index()
    if primary is None or len(gpus) <= 1:
        return f"cuda:{gpus[0]['index']}" if primary is None else f"cuda:{primary}"

    by_index = {g["index"]: g for g in gpus}
    if primary not in by_index:
        return f"cuda:{gpus[0]['index']}"

    need = estimate_mb * (1024 * 1024)
    if by_index[primary]["free_mb"] * (1024 * 1024) >= need:
        return f"cuda:{primary}"

    for gpu in gpus:
        if gpu["index"] != primary and gpu["free_mb"] * (1024 * 1024) >= need:
            print(f"[gpu-policy] {engine}: principal cuda:{primary} sem VRAM livre "
                  f"({by_index[primary]['free_mb']} MB); usando apoio cuda:{gpu['index']}")
            return f"cuda:{gpu['index']}"

    best = max(gpus, key=lambda g: g["free_mb"])
    print(f"[gpu-policy] {engine}: nenhuma GPU comporta a estimativa "
          f"({estimate_mb} MB); usando a com mais espaço livre "
          f"(cuda:{best['index']}, {best['free_mb']} MB)")
    return f"cuda:{best['index']}"


def primary_torch_index() -> int | None:
    """Índice TORCH da placa principal (alias de primary_index): o
    --cuda-device do ComfyUI usa a enumeração do torch, que é a mesma do
    launcher (GUIA §16 do módulo de músicas)."""
    return primary_index()


def bf16_on(index: int) -> bool:
    """bf16 por GPU (hardware desde Ampere, sm_80); is_bf16_supported() do
    torch olha só o device corrente e erraria em máquina híbrida."""
    try:
        import torch
        major, _minor = torch.cuda.get_device_capability(index)
        return major >= 8
    except Exception:  # noqa: BLE001
        return False
