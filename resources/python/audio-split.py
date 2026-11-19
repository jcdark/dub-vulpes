import os
import sys
import argparse
import subprocess
import json
import shutil
import time
import logging
from pathlib import Path

import numpy as np
import pandas as pd
from scipy.io import wavfile
from scipy.signal import stft, istft

# Configura o logging base para ignorar DEBUG de bibliotecas externas
logging.basicConfig(level=logging.INFO, format='%(asctime)s - %(levelname)s - %(message)s')
logging.getLogger("audio_separator").setLevel(logging.WARNING)
logging.getLogger("onnxruntime").setLevel(logging.WARNING)

# ⚠️ TRUQUE PARA O ONNX ACHAR A GPU NO WINDOWS ⚠️
# Isso pega as DLLs do CUDA que estão dentro do PyTorch e coloca no PATH do Windows
try:
    import torch
    torch_lib_path = os.path.join(os.path.dirname(torch.__file__), 'lib')
    if os.path.exists(torch_lib_path):
        os.add_dll_directory(torch_lib_path)
        os.environ['PATH'] = torch_lib_path + os.pathsep + os.environ['PATH']
except ImportError:
    pass

# O ffmpeg pode não estar no PATH herdado (o Apache/fcgid roda só com o PATH
# do sistema): o app repassa a pasta dele por variável dedicada e injeta no
# PATH antes de qualquer uso — whisperx (load_audio), ffprobe e ffmpeg CLI
_ffmpeg_dir = os.environ.get("FISHDUB_FFMPEG_DIR", "")
if _ffmpeg_dir and os.path.isdir(_ffmpeg_dir):
    os.environ['PATH'] = _ffmpeg_dir + os.pathsep + os.environ['PATH']

try:
    from audio_separator.separator import Separator
except ImportError:
    Separator = None

VIDEO_EXTS = ['.mp4', '.mkv', '.avi', '.mov', '.wmv', '.flv', '.webm', '.mpg', '.mpeg']
AUDIO_EXTS = ['.mp3', '.aac', '.flac', '.wav', '.m4a', '.ogg', '.wma']

SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
MODELS_DIR = os.path.join(SCRIPT_DIR, "models")

# Token do Hugging Face para diarização: vem do ambiente (nunca hardcode).
# No app, o valor é repassado pelo job via config('fishdub.hf_token').
HF_TOKEN = os.environ.get("FISHDUB_HF_TOKEN", "")


def get_audio_tracks_info(filepath):
    cmd = ['ffprobe', '-v', 'error', '-select_streams', 'a',
           '-show_entries', 'stream=index:stream_tags=language',
           '-of', 'json', filepath]
    result = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    if result.returncode != 0:
        return []
    data = json.loads(result.stdout)
    return data.get('streams', [])


def extract_audio(filepath, output_wav, language):
    is_video = any(filepath.lower().endswith(ext) for ext in VIDEO_EXTS)
    cmd = ['ffmpeg', '-y', '-i', filepath]

    if is_video:
        streams = get_audio_tracks_info(filepath)
        target_stream = None
        lang_lower = language.lower()
        if lang_lower != 'auto':
            lang_variants = {
                'pt': ['pt', 'por', 'pt-br', 'ptb'], 'en': ['en', 'eng'], 'es': ['es', 'spa'],
                'fr': ['fr', 'fra'], 'ja': ['ja', 'jpn'], 'zh': ['zh', 'zho', 'chi'],
                'ko': ['ko', 'kor'], 'de': ['de', 'deu', 'ger']
            }
            possible_langs = lang_variants.get(lang_lower, [lang_lower])

            for stream in streams:
                stream_lang = stream.get('tags', {}).get('language', '').lower()
                if stream_lang in possible_langs:
                    target_stream = stream['index']
                    break

            if target_stream is not None:
                cmd.extend(['-map', f'0:{target_stream}'])
                print(f"  -> Faixa de áudio no idioma '{language}' encontrada (Stream {target_stream}).")
            else:
                print(f"  -> Idioma '{language}' não encontrado. Usando faixa padrão.")
        else:
            print("  -> Idioma 'auto'. Usando faixa de áudio padrão do vídeo.")

    cmd.extend(['-ac', '2', '-ar', '44100', '-f', 'wav', output_wav])
    subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def mix_audio_files(files, output_path):
    """Soma N stems sem perder volume. O amix do ffmpeg divide a soma pelo
    número de entradas (normaliza), então compensamos com volume=N — soma
    real, independente da versão do ffmpeg (a opção normalize=0 só existe
    a partir do 4.4)."""
    n = len(files)
    cmd = ['ffmpeg', '-y']
    for f in files:
        cmd.extend(['-i', f])
    cmd.extend([
        '-filter_complex',
        f'amix=inputs={n}:duration=longest:dropout_transition=0,volume={n}',
        '-ac', '2', '-ar', '44100', output_path,
    ])
    subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def resolve_path(filename, output_dir):
    if os.path.isabs(filename) and os.path.exists(filename):
        return filename
    candidate = os.path.join(output_dir, filename)
    if os.path.exists(candidate):
        return candidate
    basename = os.path.basename(filename)
    candidate2 = os.path.join(output_dir, basename)
    if os.path.exists(candidate2):
        return candidate2
    return candidate


def find_local_model(pattern):
    if not os.path.exists(MODELS_DIR):
        return None
    for f in os.listdir(MODELS_DIR):
        if f.lower().endswith('.onnx') and pattern in f.lower():
            return f
    return None


def load_local_model(separator, model_filename, model_type="mdx"):
    local_path = os.path.join(MODELS_DIR, model_filename)
    if not os.path.exists(local_path):
        raise FileNotFoundError(f"Modelo '{model_filename}' não encontrado na pasta '{MODELS_DIR}'.")

    if not hasattr(separator, 'model_path_dict'):
        separator.model_path_dict = {}
    separator.model_path_dict[model_filename] = {"type": model_type, "path": local_path, "yaml": None}
    print(f"  Usando modelo local: {model_filename}")
    separator.load_model(model_filename=model_filename)


def safe_wav_write(output_path, sr, data):
    for attempt in range(5):
        try:
            wavfile.write(output_path, sr, data)
            return True
        except PermissionError:
            print(f"  Arquivo bloqueado (tentativa {attempt+1}/5). Feche programas que possam estar usando-o...")
            time.sleep(2)
    raise PermissionError(f"Não foi possível salvar o arquivo '{output_path}'.")


def ensemble_audio(file1, file2, output_path, mode='max'):
    try:
        sr1, data1 = wavfile.read(file1)
        sr2, data2 = wavfile.read(file2)
    except Exception as e:
        print(f"  Erro ao ler WAVs para ensemble: {e}")
        return False

    if data1.dtype == np.int16: data1 = data1.astype(np.float32) / 32768.0
    if data2.dtype == np.int16: data2 = data2.astype(np.float32) / 32768.0
    if len(data1.shape) == 1: data1 = np.column_stack((data1, data1))
    if len(data2.shape) == 1: data2 = np.column_stack((data2, data2))

    min_len = min(data1.shape[0], data2.shape[0])
    data1 = data1[:min_len]
    data2 = data2[:min_len]

    out_audio = np.zeros_like(data1, dtype=np.float32)

    for ch in range(2):
        f, t, Zxx1 = stft(data1[:, ch], fs=sr1, nperseg=2048)
        _, _, Zxx2 = stft(data2[:, ch], fs=sr1, nperseg=2048)

        mag1, mag2 = np.abs(Zxx1), np.abs(Zxx2)

        if mode == 'max':
            new_mag = np.maximum(mag1, mag2)
        else:
            new_mag = np.minimum(mag1, mag2)

        new_Zxx = new_mag * np.exp(1j * np.angle(Zxx1))
        _, new_sig = istft(new_Zxx, fs=sr1, nperseg=2048)
        out_audio[:, ch] = new_sig[:min_len]

    out_audio = np.int16(out_audio / np.max(np.abs(out_audio)) * 32767)
    return safe_wav_write(output_path, sr1, out_audio)


def identify_stems_2stem(outputs, model_filename, output_dir):
    vocals_file = None
    instr_file = None
    model_lower = model_filename.lower()
    is_vocal_primary = ('voc' in model_lower and 'inst' not in model_lower) or ('instvoc' in model_lower)

    for f in outputs:
        full_path = resolve_path(f, output_dir)
        fl = f.lower()
        if '(vocals)' in fl or '(vocal)' in fl: vocals_file = full_path
        elif '(instrumental)' in fl or '(instrument)' in fl: instr_file = full_path
        else:
            if is_vocal_primary:
                if vocals_file is None: vocals_file = full_path
            else:
                if instr_file is None: instr_file = full_path
    return vocals_file, instr_file


def run_demucs(temp_wav, base_name, temp_dir, out_dir, want_vocal, want_background, device_choice):
    print("  Iniciando separação com Demucs oficial (4 stems)...")
    demucs_out_dir = os.path.join(temp_dir, "demucs_out")
    # Demucs suporta apenas cuda/cpu; --device dml cai para cpu (DirectML não é
    # suportado pelo Demucs).
    device = resolve_device(device_choice, "demucs")
    demucs_device = device if device == "cpu" or device.startswith("cuda") else "cpu"
    if device == "dml":
        print("  Aviso: Demucs não suporta DirectML; executando em CPU.")
    # Roda pelo MESMO interpretador que executa este script: o executável
    # 'demucs' do PATH pode pertencer a outro ambiente Python (ex.: torch sem
    # CUDA), enquanto o ambiente atual tem a instalação correta.
    cmd = [sys.executable, "-m", "demucs", "-n", "htdemucs", "-d", demucs_device,
           "-o", demucs_out_dir, temp_wav]
    process = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)

    if process.returncode != 0:
        print("  ERRO ao rodar o Demucs:", file=sys.stderr)
        print((process.stderr or process.stdout or "")[-2000:], file=sys.stderr)
        sys.exit(1)

    wav_basename = os.path.splitext(os.path.basename(temp_wav))[0]
    stems_dir = os.path.join(demucs_out_dir, "htdemucs", wav_basename)
    vocals_file = os.path.join(stems_dir, "vocals.wav")
    drums_file = os.path.join(stems_dir, "drums.wav")
    bass_file = os.path.join(stems_dir, "bass.wav")
    other_file = os.path.join(stems_dir, "other.wav")

    final_voc_path = os.path.join(out_dir, f"{base_name}_Vocal.wav")
    if want_vocal and os.path.exists(vocals_file):
        shutil.move(vocals_file, final_voc_path)
        print("  -> Vocal salvo.")

    if want_background and os.path.exists(drums_file) and os.path.exists(bass_file):
        # Background = COMPLEMENTO exato do vocal: drums + bass + other.
        # Em áudio de filme/série/documentário quase não há bateria/baixo
        # reais — o ambiente, a música de cena e os efeitos vivem no stem
        # "other"; sem ele o background sai quase vazio.
        stems = [drums_file, bass_file]
        if os.path.exists(other_file):
            stems.append(other_file)
        bg_temp = os.path.join(temp_dir, f"{base_name}_bg_mix.wav")
        mix_audio_files(stems, bg_temp)
        shutil.move(bg_temp, os.path.join(out_dir, f"{base_name}_Background.wav"))
        print("  -> Background (Bateria+Baixo+Outros) salvo.")

    if want_vocal and not os.path.exists(final_voc_path):
        print("  ERRO: o Demucs não gerou o stem de vocal.", file=sys.stderr)
        sys.exit(1)
    if want_background and not os.path.exists(os.path.join(out_dir, f"{base_name}_Background.wav")):
        print("  ERRO: o Demucs não gerou o stem de background.", file=sys.stderr)
        sys.exit(1)

    try: shutil.rmtree(demucs_out_dir)
    except Exception: pass

    return final_voc_path if want_vocal else None


def split_by_speakers(vocal_wav_path, base_name, out_dir, language, device_choice):
    print("\n  🎙️ Iniciando Split de Vozes com WhisperX...")
    try:
        import torch
        import whisperx
        from whisperx.diarize import DiarizationPipeline
    except ImportError:
        print("  ERRO: Biblioteca WhisperX não instalada. Instale com: pip install -U whisperx")
        return

    # WhisperX não suporta DirectML: --device dml cai para cpu (com aviso).
    device = resolve_device(device_choice, "whisperx")
    if device == "dml":
        print("  Aviso: WhisperX não suporta DirectML; executando em CPU.")
        device = "cpu"
    print(f"  Usando dispositivo: {device.upper()}")

    lang_for_whisper = None if language == 'auto' else language

    print(f"  Carregando modelo Whisper (Idioma: {language.upper()})...")
    ct_dev, ct_index = ct_device_split(device)
    model = whisperx.load_model("medium", ct_dev, device_index=ct_index, compute_type="int8" if device == "cpu" else "float16", language=lang_for_whisper)

    audio = whisperx.load_audio(vocal_wav_path)
    result = model.transcribe(audio, batch_size=16, language=lang_for_whisper)

    detected_lang = result.get("language", "desconhecido")
    print(f"  -> Idioma detectado pelo Whisper: {detected_lang.upper()}")

    print("  Alinhando transcrição...")
    try:
        model_a, metadata = whisperx.load_align_model(language_code=detected_lang, device=device)
        result = whisperx.align(result["segments"], model_a, metadata, audio, device, return_char_alignments=False)
    except Exception as e:
        print(f"  Aviso: Alinhamento falhou ({e}). Usando timestamps brutos.")

    print("  Identificando locutores (Diarização)...")
    try:
        from whisperx.diarize import DiarizationPipeline
        import torch

        if not HF_TOKEN:
            print("  ERRO: FISHDUB_HF_TOKEN não configurada (necessária para diarização).", file=sys.stderr)
            sys.exit(2)

        diarize_pipeline = DiarizationPipeline(use_auth_token=HF_TOKEN, device=device)

        # Roda a diarização. O WhisperX retorna um DataFrame com colunas: start, end, speaker
        diarize_segments = diarize_pipeline(vocal_wav_path, min_speakers=1, max_speakers=10)

        # Se não for DataFrame, tentamos converter (mas DiarizeOutput geralmente é compatível)
        if not isinstance(diarize_segments, pd.DataFrame):
            diarize_df = pd.DataFrame(diarize_segments)
        else:
            diarize_df = diarize_segments

        # Agora atribuímos os locutores aos segmentos de transcrição
        if "segments" in result:
            result = whisperx.assign_word_speakers(diarize_df, result)
            final_segments = result["segments"]
        else:
            # Se não houver transcrição, usamos os segmentos da diarização diretamente
            final_segments = diarize_df.to_dict('records')

    except Exception as e:
        print(f"  ERRO na diarização: {e}")
        import traceback
        traceback.print_exc()
        return

    split_base_dir = os.path.join(out_dir, base_name)
    os.makedirs(split_base_dir, exist_ok=True)

    speakers_dict = {}
    seg_count = 0

    print("  Cortando áudios e separando por locutor...")
    for segment in final_segments:
        speaker = segment.get("speaker", "Locutor_Desconhecido")
        start = segment.get("start", 0)
        end = segment.get("end", 0)

        if speaker not in speakers_dict:
            spk_num = speaker.split('_')[-1] if '_' in speaker else speaker
            nice_name = f"Locutor {spk_num}"
            speakers_dict[speaker] = {
                "folder": os.path.join(split_base_dir, nice_name)
            }
            os.makedirs(speakers_dict[speaker]["folder"], exist_ok=True)

        seg_count += 1
        speaker_folder = speakers_dict[speaker]["folder"]
        out_audio_path = os.path.join(speaker_folder, f"segmento_{seg_count:04d}.wav")

        cmd = [
            'ffmpeg', '-y', '-i', vocal_wav_path,
            '-ss', str(start), '-to', str(end),
            '-ac', '2', '-ar', '44100', out_audio_path
        ]
        subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

    print(f"  -> Split concluído! {len(speakers_dict)} locutor(es) identificado(s).")


_ENV_PROFILE = None


def load_env_profile():
    """Perfil de ambiente do fishDub (storage/app/env-profile.json), cacheado.
    O caminho vem da env FISHDUB_ENV_PROFILE (passada pelos jobs) com fallback
    relativo ao projeto."""
    global _ENV_PROFILE
    if _ENV_PROFILE is None:
        path = os.environ.get("FISHDUB_ENV_PROFILE") or os.path.abspath(
            os.path.join(SCRIPT_DIR, "..", "..", "storage", "app", "env-profile.json"))
        try:
            with open(path, "r", encoding="utf-8") as handle:
                _ENV_PROFILE = json.load(handle)
        except Exception:
            _ENV_PROFILE = {}
    return _ENV_PROFILE


def resolve_device(choice, component=None):
    """Resolve --device para um componente (whisperx/demucs/onnx):
    explícito valida; 'auto' usa o device_hint do env-profile por componente
    (fallback torch.cuda). 'cuda' exige GPU disponível. O índice da GPU vem
    da política (gpu_policy: placa principal escolhida nas Configurações →
    Hardware; GPU única é a principal direto) — nunca 'cuda' genérico, que
    cai na GPU 0 mesmo quando o wheel não tem kernels para ela."""
    if choice == "auto":
        hint = (load_env_profile().get("device_hint") or {}).get(component) if component else None
        if hint in ("cuda", "cpu", "dml"):
            choice = hint
        else:
            try:
                import torch
                choice = "cuda" if torch.cuda.is_available() else "cpu"
            except ImportError:
                return "cpu"
    if choice == "cuda":
        try:
            import torch
            if not torch.cuda.is_available():
                print("ERRO: GPU CUDA não disponível; use --device cpu ou auto", file=sys.stderr)
                sys.exit(2)
        except ImportError:
            print("ERRO: PyTorch não instalado; use --device cpu", file=sys.stderr)
            sys.exit(2)
        from gpu_policy import primary_device
        return primary_device()
    return choice


def ct_device_split(device):
    """Separa 'cuda:N' em (device, device_index) para o ctranslate2 — o
    faster-whisper (WhisperX) não aceita o sufixo ':N' no device string
    ('unsupported device cuda:1'): precisa de device='cuda' + device_index."""
    if device.startswith("cuda:") and device[5:].isdigit():
        return "cuda", int(device[5:])
    return device, 0


def onnx_providers(choice):
    """Execution providers do ONNX separator conforme o dispositivo."""
    device = resolve_device(choice, "onnx")
    if device == "dml":
        return ["DmlExecutionProvider", "CPUExecutionProvider"]
    if device.startswith("cuda"):
        return ["CUDAExecutionProvider", "CPUExecutionProvider"]
    return ["CPUExecutionProvider"]


def format_srt_time(seconds):
    """Segundos -> 'HH:MM:SS,mmm' (formato lido pelo SubtitleParser::parseSrt)."""
    ms = max(0, int(round(seconds * 1000)))
    hours, rem = divmod(ms, 3_600_000)
    minutes, rem = divmod(rem, 60_000)
    secs, ms = divmod(rem, 1000)
    return f"{hours:02d}:{minutes:02d}:{secs:02d},{ms:03d}"


def transcribe_file(input_path, model_name, language, device_choice, out_path):
    """Modo --transcribe: WhisperX com timestamps; grava JSON + SRT."""
    try:
        import whisperx
    except ImportError:
        print("ERRO: Biblioteca WhisperX não instalada. Instale com: pip install -U whisperx", file=sys.stderr)
        sys.exit(2)

    # Cache de modelos (Whisper/align) no diretório do projeto quando configurado
    models_dir = os.environ.get("FISHDUB_MODELS_DIR")
    if models_dir:
        os.makedirs(models_dir, exist_ok=True)
        os.environ.setdefault("HF_HOME", models_dir)

    device = resolve_device(device_choice, "whisperx")
    if device == "dml":
        print("[whisperx] aviso: DirectML não suportado; executando em CPU.", file=sys.stderr)
        device = "cpu"
    print(f"[whisperx] dispositivo: {device.upper()}")

    lang = None if language == "auto" else language

    audio = whisperx.load_audio(input_path)

    print(f"[whisperx] carregando modelo {model_name}...")
    ct_dev, ct_index = ct_device_split(device)
    model = whisperx.load_model(
        model_name, ct_dev,
        device_index=ct_index,
        compute_type="float16" if device.startswith("cuda") else "int8",
        language=lang,
    )

    print("[whisperx] transcrevendo...")
    result = model.transcribe(audio, batch_size=16, language=lang)
    detected = result.get("language", language)

    print("[whisperx] alinhando...")
    try:
        model_a, metadata = whisperx.load_align_model(language_code=detected, device=device)
        aligned = whisperx.align(result["segments"], model_a, metadata, audio, device, return_char_alignments=False)
        raw_segments = aligned.get("segments", [])
    except Exception as exc:  # idioma sem modelo de alinhamento -> segue sem words
        print(f"[whisperx] aviso: alinhamento falhou ({exc}); usando timestamps brutos.", file=sys.stderr)
        raw_segments = result.get("segments", [])

    segments = []
    for seg in raw_segments:
        entry = {
            "start": round(float(seg.get("start", 0.0)), 3),
            "end": round(float(seg.get("end", 0.0)), 3),
            "text": str(seg.get("text") or "").strip(),
        }
        words = seg.get("words")
        if words:
            entry["words"] = [
                {
                    "start": round(float(w.get("start", 0.0)), 3),
                    "end": round(float(w.get("end", 0.0)), 3),
                    "word": str(w.get("word", w.get("text", "")) or ""),
                }
                for w in words
            ]
        segments.append(entry)

    duration = segments[-1]["end"] if segments else 0.0

    payload = {
        "language": detected,
        "model": model_name,
        "device": device,
        "duration": round(float(duration), 3),
        "segments": segments,
    }

    out = Path(out_path)
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(payload, ensure_ascii=False, indent=1), encoding="utf-8")

    srt_path = out.with_suffix(".srt")
    lines = []
    for index, seg in enumerate(segments, 1):
        lines.append(str(index))
        lines.append(f"{format_srt_time(seg['start'])} --> {format_srt_time(seg['end'])}")
        lines.append(seg["text"])
        lines.append("")
    srt_path.write_text("\n".join(lines), encoding="utf-8")

    print(f"[whisperx] {len(segments)} segmentos -> {out.name} / {srt_path.name}")


def separate_vocals(input_path, device_choice, out_dir):
    """Modo --separate-vocals (módulo de músicas, GUIA §8): Demucs htdemucs
    two-stems — vocals/no_vocals em <out_dir>/htdemucs/<base>/. Placa pelo
    pick_device da policy (principal → apoio; REGRAS §5 do módulo), SEM
    CUDA_VISIBLE_DEVICES fixo."""
    try:
        import importlib.util
        if importlib.util.find_spec('demucs') is None:
            print("ERRO: Para usar --separate-vocals, instale o Demucs oficial (pip install -U demucs)", file=sys.stderr)
            sys.exit(2)
    except (ImportError, ValueError):
        print("ERRO: Para usar --separate-vocals, instale o Demucs oficial (pip install -U demucs)", file=sys.stderr)
        sys.exit(2)

    device = resolve_device(device_choice, "demucs")
    demucs_device = device if device == "cpu" or device.startswith("cuda") else "cpu"
    if device == "dml":
        print("  Aviso: Demucs não suporta DirectML; executando em CPU.")

    # pick_device da policy quando 'auto': principal se comporta, senão a de
    # apoio (estimativa ~3 GB do htdemucs) — REGRAS §5 do módulo de músicas
    if device_choice == "auto" and demucs_device.startswith("cuda"):
        try:
            from gpu_policy import pick_device as policy_pick_device
            demucs_device = policy_pick_device("demucs", 3000)
        except Exception as exc:  # noqa: BLE001 — sem policy: segue o resolve padrão
            print(f"  Aviso: gpu_policy.pick_device falhou ({exc}); usando {demucs_device}")

    print(f"  Iniciando separação vocal/instrumental com Demucs two-stems (device: {demucs_device})...")

    demucs_out_dir = os.path.join(out_dir, "separate_vocals")
    cmd = [sys.executable, "-m", "demucs", "--two-stems", "vocals", "-n", "htdemucs",
           "-d", demucs_device, "-o", demucs_out_dir, input_path]
    process = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)

    if process.returncode != 0:
        print("  ERRO ao rodar o Demucs two-stems:", file=sys.stderr)
        print((process.stderr or process.stdout or "")[-2000:], file=sys.stderr)
        sys.exit(1)

    wav_basename = os.path.splitext(os.path.basename(input_path))[0]
    stems_dir = os.path.join(demucs_out_dir, "htdemucs", wav_basename)
    vocals_file = os.path.join(stems_dir, "vocals.wav")
    no_vocals_file = os.path.join(stems_dir, "no_vocals.wav")

    for stem_path in (vocals_file, no_vocals_file):
        if not os.path.exists(stem_path):
            print(f"  ERRO: o Demucs não gerou {stem_path}", file=sys.stderr)
            sys.exit(1)

    print(f"  -> Vocal: {vocals_file}")
    print(f"  -> Instrumental: {no_vocals_file}")
    return vocals_file, no_vocals_file


def main():
    parser = argparse.ArgumentParser(
        description="Extrai e separa faixas de áudio (Voz e Background) usando IA.",
        formatter_class=argparse.RawTextHelpFormatter,
        epilog="""
━━━ EXEMPLOS DE USO ━━━

  python audio-split.py
      Modo padrão. Extrai Voz e Background usando 1 modelo MDX local.

  python audio-split.py --ensemble true
      MODO ENSEMBLE: Usa 2 modelos MDX locais em conjunto.

  python audio-split.py --effects true
      MODO DEMUCS: Usa o pacote oficial Demucs (Meta AI).

  python audio-split.py --split true --language auto
      MODO SPLIT DE VOZES: Usa WhisperX e separa os áudios em pastas.

  python audio-split.py --transcribe input.flac --model medium --language pt
      MODO TRANSCRIÇÃO: gera transcription.json (segmentos com timestamps)
      e transcription.srt ao lado (formato compatível com o import do app).

  python audio-split.py --effects true --device cpu
      Força um dispositivo: auto (padrão), cuda, cpu ou dml.
      'dml' (DirectML, placas AMD/Intel) vale só para o caminho ONNX;
      Demucs e WhisperX caem para CPU com aviso.
"""
    )
    parser.add_argument('--language', type=str, default='pt')
    parser.add_argument('--vocal', type=str, default='true', choices=['true', 'false'])
    parser.add_argument('--background', type=str, default='true', choices=['true', 'false'])
    parser.add_argument('--effects', type=str, default='false', choices=['true', 'false'])
    parser.add_argument('--ensemble', type=str, default='false', choices=['true', 'false'])
    parser.add_argument('--split', type=str, default='false', choices=['true', 'false'])
    parser.add_argument('--device', type=str, default='auto', choices=['auto', 'cuda', 'cpu', 'dml'])
    parser.add_argument('--transcribe', type=str, default=None,
                        help='arquivo de mídia para transcrever (executa SÓ a transcrição)')
    parser.add_argument('--separate-vocals', type=str, default=None, dest='separate_vocals',
                        help='arquivo de mídia para separar vocal/instrumental (Demucs two-stems; '
                             'executa SÓ a separação — módulo de músicas)')
    parser.add_argument('--model', type=str, default='medium', choices=['small', 'medium', 'large-v3'])
    parser.add_argument('--out', type=str, default='transcription.json',
                        help='caminho do JSON de saída (o .srt é gerado ao lado)')

    args = parser.parse_args()

    print(f"Modo de dispositivo: {args.device.upper()}"
          + (f" (hints: {json.dumps(load_env_profile().get('device_hint') or {})})" if args.device == "auto" else ""))

    if args.transcribe:
        transcribe_file(args.transcribe, args.model, args.language, args.device, args.out)
        return

    if args.separate_vocals:
        separate_vocals(args.separate_vocals, args.device, '.')
        return

    want_vocal = args.vocal == 'true'
    want_background = args.background == 'true'
    separate_effects = args.effects == 'true'
    use_ensemble = args.ensemble == 'true'
    use_split = args.split == 'true'

    if use_split and not want_vocal:
        want_vocal = True

    if not want_vocal and not want_background:
        print("Erro: Escolha extrair Vocal ou Background.")
        sys.exit(1)

    voc_model = find_local_model('voc') or find_local_model('vocal')
    inst_model = find_local_model('inst') or find_local_model('main')

    if separate_effects:
        # O demucs roda como MÓDULO do próprio interpretador (run_demucs usa
        # sys.executable -m demucs) — verificar o pacote neste ambiente, não
        # um executável no PATH (o PATH pode nem ter o Scripts/ da venv, ou
        # apontar para o demucs de OUTRA instalação, exatamente o que se
        # quer evitar).
        try:
            import importlib.util
            has_demucs = importlib.util.find_spec('demucs') is not None
        except (ImportError, ValueError):
            has_demucs = False
        if not has_demucs:
            print("ERRO: Para usar --effects true, instale o Demucs oficial (pip install -U demucs)")
            sys.exit(1)
    else:
        if Separator is None:
            print("ERRO: Biblioteca audio-separator não instalada (pip install audio-separator)")
            sys.exit(1)

        if use_ensemble and (not voc_model or not inst_model):
            print("ERRO: Para o Ensemble, coloque Voz e Instrumental (.onnx) na pasta 'modelos'.")
            sys.exit(1)

        if not voc_model and not use_ensemble:
            print("ERRO: Nenhum modelo MDX de Voz (.onnx) na pasta 'modelos'.")
            sys.exit(1)

    script_name = os.path.basename(__file__)
    files = [f for f in os.listdir('.') if os.path.isfile(f) and f != script_name and not f.startswith('extrair_faixas')]
    media_files = [f for f in files if any(f.lower().endswith(ext) for ext in VIDEO_EXTS + AUDIO_EXTS)]

    if not media_files:
        print("Nenhum arquivo de mídia encontrado.")
        sys.exit(0)

    print(f"Encontrados {len(media_files)} arquivo(s).\n")

    out_dir = "extraction"
    os.makedirs(out_dir, exist_ok=True)
    temp_dir = ".temp_extract"
    os.makedirs(temp_dir, exist_ok=True)

    for index, media_file in enumerate(media_files, 1):
        print("=" * 60)
        print(f"[{index}/{len(media_files)}] Processando: {media_file}")
        base_name = os.path.splitext(media_file)[0]
        temp_wav = os.path.join(temp_dir, f"{base_name}_original.wav")
        final_voc_path = os.path.join(out_dir, f"{base_name}_Vocal.wav")

        print("  Extraindo áudio com FFmpeg...")
        try:
            extract_audio(media_file, temp_wav, args.language)
        except Exception as e:
            print(f"  ERRO ao extrair: {e}")
            continue

        try:
            if separate_effects:
                run_demucs(temp_wav, base_name, temp_dir, out_dir, want_vocal, want_background, args.device)

            elif use_ensemble:
                print("  Iniciando MODO ENSEMBLE (Isolamento duplo)...")
                # O log_level é forçado direto no construtor para garantir que o DEBUG suma
                separator = Separator(output_dir=temp_dir, log_level=logging.WARNING)
                separator.onnx_execution_provider = onnx_providers(args.device)

                print(f"  [1/2] Processando com {voc_model}...")
                load_local_model(separator, voc_model, "mdx")
                out1 = separator.separate(temp_wav)
                voc1, inst1 = identify_stems_2stem(out1, voc_model, temp_dir)

                print(f"  [2/2] Processando com {inst_model}...")
                load_local_model(separator, inst_model, "mdx")
                out2 = separator.separate(temp_wav)
                voc2, inst2 = identify_stems_2stem(out2, inst_model, temp_dir)

                if want_vocal and voc1 and voc2:
                    print("  Aplicando Max Spec (Vocals Ensemble)...")
                    if ensemble_audio(voc1, voc2, final_voc_path, mode='max'):
                        print("  -> Vocal (Ensemble) salvo.")

                if want_background and inst1 and inst2:
                    print("  Aplicando Min Spec (Instrumental Ensemble)...")
                    inst_out = os.path.join(out_dir, f"{base_name}_Background.wav")
                    if ensemble_audio(inst1, inst2, inst_out, mode='min'):
                        print("  -> Background (Ensemble) salvo.")

                for f in out1 + out2:
                    p = resolve_path(f, temp_dir)
                    if os.path.exists(p): os.remove(p)

            else:
                print("  Iniciando separação 2-stem (1 modelo)...")
                # O log_level é forçado direto no construtor para garantir que o DEBUG suma
                separator = Separator(output_dir=temp_dir, log_level=logging.WARNING)
                separator.onnx_execution_provider = onnx_providers(args.device)
                load_local_model(separator, voc_model, "mdx")

                outputs = separator.separate(temp_wav)
                vocals_file, instr_file = identify_stems_2stem(outputs, voc_model, temp_dir)

                if want_vocal and vocals_file:
                    shutil.move(vocals_file, final_voc_path)
                    print("  -> Vocal salvo.")

                if want_background and instr_file:
                    shutil.move(instr_file, os.path.join(out_dir, f"{base_name}_Background.wav"))
                    print("  -> Background salvo.")

                for f in outputs:
                    p = resolve_path(f, temp_dir)
                    if os.path.exists(p): os.remove(p)

            if use_split and os.path.exists(final_voc_path):
                split_by_speakers(final_voc_path, base_name, out_dir, args.language, args.device)

        except Exception as e:
            print(f"  ERRO durante a separação: {e}")
            import traceback
            traceback.print_exc()

        finally:
            if os.path.exists(temp_wav):
                os.remove(temp_wav)
        print()

    try: os.rmdir(temp_dir)
    except OSError: pass

    print("=" * 60)
    print(f"Concluído! Arquivos em '{out_dir}'.")

if __name__ == "__main__":
    main()
