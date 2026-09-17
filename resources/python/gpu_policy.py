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
                "supported": f"sm_{major * 10 + _minor}" in archs,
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


def bf16_on(index: int) -> bool:
    """bf16 por GPU (hardware desde Ampere, sm_80); is_bf16_supported() do
    torch olha só o device corrente e erraria em máquina híbrida."""
    try:
        import torch
        major, _minor = torch.cuda.get_device_capability(index)
        return major >= 8
    except Exception:  # noqa: BLE001
        return False
