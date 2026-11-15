"""Lista as GPUs na ordem do runtime CUDA (torch).

Fonte da ordem CUDA usada pelo ggml (audio.cpp do Drama-3): o índice do
nvidia-smi (NVML) PODE divergir do índice CUDA — visto em 15/11/2026, quando
a ordem das placas inverteu entre boots (nvidia-smi 0 = RTX 5060 Ti, mas o
ggml enumerava cuda:0 = RTX 4060 Ti) e o Drama-3 tentou carregar o GGUF de
~10,5 GB numa placa de 8 GB (CUDA out of memory). O torch segue o mesmo
runtime CUDA do ggml, então a ordem casa.

Saída: JSON `[{index, name, vram_total_mb}]` (lista vazia sem CUDA).
"""
import json

import torch

gpus = []
if torch.cuda.is_available():
    for i in range(torch.cuda.device_count()):
        props = torch.cuda.get_device_properties(i)
        gpus.append({
            'index': i,
            'name': props.name,
            'vram_total_mb': int(props.total_memory // (1024 * 1024)),
        })

print(json.dumps(gpus))
