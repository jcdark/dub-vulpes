<p align="center">
  <a href="README.md">🇺🇸 English</a> · <a href="README_PTBR.md">🇧🇷 Português (Brasil)</a>
</p>

<p align="center">
  <img src="public/images/logo-horizontal.png" alt="Dub Vulpes" width="420">
</p>

<h1 align="center">Dub Vulpes</h1>

<p align="center">
  <strong>AI dubbing — 100% local, 100% free.</strong><br>
  Transcribe, generate cloned voices, convert voice timbres and export the full dub —
  on your machine or in the cloud, your choice.
</p>

<p align="center">
  <img src="https://img.shields.io/badge/version-0.2.7-blue" alt="Version 0.2.7">
  <img src="https://img.shields.io/badge/license-GPL--3.0-green" alt="License GPL-3.0">
  <img src="https://img.shields.io/badge/platform-Windows%20%7C%20Web%20(self--hosted)-lightgrey" alt="Platforms">
  <img src="https://img.shields.io/badge/languages-pt%20%7C%20en%20%7C%20es%20%7C%20fr%20%7C%20zh-orange" alt="UI languages">
</p>

---

## What is Dub Vulpes?

**Dub Vulpes** is an open-source dubbing studio for videos and audiobooks. It covers
the full workflow: import your video (or SRT), the app **transcribes with diarization**,
organizes everything into a **multi-track audio editor**, generates AI dubbed voices
(with **voice cloning** from a reference clip), lets you **convert the timbre** of each
track, separates **stems** (music/effects/dialogue) and renders the final
**mixdown** to FLAC or video.

The key difference: **you choose where the AI runs**.

- **Local mode** — voice engines run on **your GPU** (Chatterbox, Qwen3, OmniVoice,
  Fish Speech, Drama-3, Seed-VC, WhisperX). No audio ever leaves your machine.
- **Cloud mode** — use your own **Fish Audio** or **ElevenLabs** API key for managed
  service quality. The keys are yours, stored in your own application.

The interface is available in **Portuguese, English, Spanish, French and Chinese**
(AI-translated — community reviews are welcome).

### Main features

- 🎬 Projects → chapters → tracks/clips, with a DAW-style multi-track editor (autosave, move, split)
- 📝 Automatic transcription with diarization (**WhisperX**) and SRT import
- 🗣️ TTS with **voice cloning** from a reference clip (cloud or local)
- 🎭 **Voice conversion (STS)** — including a per-track reference voice
- ✨ Voice creation/design (Qwen3 VoiceDesign, Fish Audio, ElevenLabs)
- 🎚️ Stem separation (**Demucs** / **MDX** via audio-separator)
- 🔊 Mixdown and export (FLAC, audio, SRT and video)
- 📚 Audiobook mode (books → chapters → ordered audios)
- 😊 Emotion library and voice descriptors
- ☁️ Per-project Google Drive backup (under development)
- 🖥️ **Desktop** app for Windows or **self-hosted web**

---

## Supported engines and models

All engines (cloud and local) share the same internal contract — switching happens in
**Settings → Engines**, no code required.

### Cloud (your own API key)

| Engine | Use | Model | Notes |
|---|---|---|---|
| **Fish Audio** | TTS + cloning | **S3-Pro / S3-Pro (Free) / S2.1-Pro / S2-Pro / Drama-3** — selectable in Settings | key stored in the app |
| **ElevenLabs** | TTS | `eleven_multilingual_v2` (configurable) | per-user key |

### Local (run on your GPU)

| Engine | Use | Model license | Requirement |
|---|---|---|---|
| **Chatterbox Multilingual V3** | TTS (23 languages) | MIT | ai-runner sidecar |
| **Qwen3-TTS 0.6B** (+ VoiceDesign 1.7B) | TTS + voice design | Apache 2.0 | ai-runner sidecar |
| **OmniVoice** | Zero-shot TTS (600+ languages) | Apache 2.0 | dedicated sidecar |
| **Fish Speech V1 — S1-mini** (~0.5B) | TTS | CC-BY-NC-SA (**personal use**) | dedicated server |
| **Fish Speech V2 — S2-Pro** (4B) | TTS | official model | ⚠️ **under development** |
| **Fish Drama-3 — small** (GGUF, expressive TTS) | TTS | Fish Audio Community (**non-commercial** below US$ 500k/yr) | dedicated audio.cpp server — ~10.5 GB of VRAM (quantized model fits a 16 GB GPU) |
| **Chatterbox VC** | STS (timbre conversion) | MIT | ai-runner sidecar |
| **Seed-VC V2** | STS (timbre conversion) | official model | dedicated sidecar |

> **Install flow:** Seed-VC and OmniVoice install automatically on first use. The
> **S1-mini** and **Drama-3** models are **installed manually** — an **Install**
> button on the engine card in Settings → Engines downloads everything with a
> step-by-step progress modal (no terminal needed).

> **More models are coming.** Dub Vulpes is a **non-profit** open-source project: new
> engines and voice models will be added **gradually**, as they become viable for the
> community (weights license, hardware requirements, quality). Suggestions are very
> welcome.

### Transcription and stems (local Python pipeline)

| Task | Tool | Notes |
|---|---|---|
| Transcription + diarization | **WhisperX** | SRT ready for dubbing |
| Stem separation | **Demucs** / **MDX** (audio-separator) | music / effects / dialogue |

---

## Installation — Desktop (Windows)

> Windows is the current target: **builds for Linux and a Pinokio distribution are
> planned for future releases.**

1. Download the latest installer from **Releases** (`Dub Vulpes-x.y.z-setup.exe`).
2. Run the assisted setup (4 steps): **language** → **Terms of Use + Privacy Policy** →
   **GPL-3.0** → **install folder**. No admin required (per-user install).
3. On first launch the app sets everything up by itself: local SQLite database migrated,
   embedded PHP server and queue worker — no terminal, no database to install.

**Requirements**

- Windows 10 or later
- Updated NVIDIA GPU — recommended for **local engines** (see table above)
- `ffmpeg`/`ffprobe` on PATH for mixdown/video export (bundling FFmpeg is on the
  project roadmap)

**First steps inside the app**

- Create your local account (the database is exclusive to your machine).
- **Settings → Engines**: add your Fish Audio/ElevenLabs key (cloud mode).
- **Settings → System** (or the first-launch modal): add your **Hugging Face token** to
  install local engines. If your machine already has a token in environment variables
  (`FISHDUB_HF_TOKEN`, `HF_TOKEN` or `HUGGING_FACE_HUB_TOKEN`), it is used
  automatically — a token saved in the app specializes Dub Vulpes and takes precedence.
- Local engines show as *"runner inactive"* until the embedded Python runtime is
  available (item under development on the roadmap) — cloud engines already work.

> Silent install (scripts/CI): `setup.exe /S`. The installer is unsigned
> (community project) — SmartScreen may ask for confirmation.

---

## Installation — Web (self-hosted / development)

### Prerequisites

- **PHP ≥ 8.3** with extensions `curl`, `pdo_pgsql`/`pdo_sqlite`, `openssl`, `mbstring`,
  `fileinfo`, `dom`, `xml`, `zip`, `gd`
- **Composer 2** and **Node 20+** (22 recommended)
- **Python 3.10–3.11** on PATH (for the local engines venv)
- **`ffmpeg`/`ffprobe`** on PATH (upload, mixdown, split, audio generation)
- **PostgreSQL** (or SQLite) — migrations are database-agnostic
- CA bundle configured in `php.ini` (`curl.cainfo`) **or** `FISH_CA_BUNDLE` in `.env`
  (otherwise external HTTPS calls fail with certificate errors)

### Step by step

```bash
git clone https://github.com/jcdark/projeto-dub-vulpes.git
cd dub-vulpes

composer install
npm install
cp .env.example .env        # set your database and keys
php artisan key:generate
php artisan migrate

php artisan fish:env            # detects GPU/hardware and shows the profile (installs nothing)
php artisan fish:env --install  # creates the Python venv with the right profile (CUDA/DirectML/CPU)

php artisan queue:work        # queue (required for jobs) — run in another terminal
npm run build                 # production assets
php artisan serve             # or Apache/Nginx pointing to public/
```

For development with hot reload: `npm run dev` (Vite) alongside `artisan serve`.

### Additional local engines (optional)

Seed-VC and OmniVoice install automatically on first use. The **S1-mini** and
**Drama-3** are installed by the **Install button** on their card in Settings →
Engines — or, from the terminal:

```bash
php artisan fish:engines --install=fish-speech --weights=v1   # S1-mini (runs on 12 GB)
# Fish Speech V2 (S2-Pro): under development
php artisan fish:engines --install=seed-vc                    # Seed-VC V2 (STS)
php artisan fish:engines                                      # installed report
```

Each engine gets its own clone and venv under `engines/` and starts automatically when
a job needs it — day-to-day use requires no terminal.

---

## Hardware

| Profile | Requirement | What runs accelerated |
|---|---|---|
| **CUDA** (recommended) | NVIDIA, driver ≥ 12.4 | everything: local TTS/STS, WhisperX (`float16`), stems |
| **DirectML** | AMD/Intel | MDX stems; rest on CPU |
| **CPU** | any machine | everything runs (`int8`), just slower |

**Dual-GPU ready:** the system is prepared to use **two video cards in parallel** — you
pick a **primary** GPU and a **support** GPU (Settings → Hardware) and models are loaded
on separate boards according to available VRAM, with automatic fallback. Cards are
matched by name (the `nvidia-smi` order can differ from torch's), so the assignment is
stable across reboots.

Practical reference: an **RTX 3060 12 GB** comfortably runs S1-mini, Chatterbox,
Qwen3-TTS, OmniVoice, WhisperX and stem separation. The **Drama-3 small** (GGUF
~10.5 GB) fits entirely on a **16 GB** GPU. The **S2-Pro (4B)** needs **≥ 24 GB of
VRAM**. Local voices pick GPUs automatically (primary + support policy, with
VRAM-based fallback).

---

## License

The **source code** of Dub Vulpes is distributed under the
**GNU General Public License v3.0 (GPL-3.0)** — free software, **free forever**: to
use, study, modify and redistribute are freedoms guaranteed by the license (official
text in the [`LICENSE`](LICENSE) file).

**Attention to model weights**: each AI engine carries the license of the project that
maintains it — **Chatterbox** (MIT), **Qwen3-TTS** and **OmniVoice** (Apache 2.0) are
permissive; the **Fish Speech V1 (S1-mini)** weights are **CC-BY-NC-SA** (**personal /
non-commercial use**) and **Drama-3** uses the **Fish Audio Community License**
(free for non-commercial use; limited commercial use below US$ 500k annual revenue).
Weights are not part of this repository: they are downloaded from official sources on
first load, under their respective licenses.

The **Terms of Use** and **Privacy Policy** are in [`docs/`](docs/)
(legal review in progress).

---

## Supporting the project

Dub Vulpes is a **community project with no company behind it**: no legal entity, no
subscription, **free forever** — the philosophy is 100% local and user freedom.

You can support it in several ways:

- ⭐ **Using and spreading the word** — real-world feedback is what helps most
- 🐞 **Reporting issues** — bugs, varied hardware, improvement suggestions
- 💻 **Contributing code** — PRs are welcome (fixes, new engines, translations for the
  5 interface languages)
- 💰 **Voluntary financial support** — donations are processed exclusively by external
  platforms (e.g. GitHub Sponsors, Ko-fi, Apoia.se); the official channel is being
  defined and will be announced here

---

## Documentation

| Doc | Content |
|---|---|
| [`docs/INSTALACAO.md`](docs/INSTALACAO.md) | Full development environment |
| [`docs/ENGINES.md`](docs/ENGINES.md) | Voice engines: contracts, install and operation |
| [`docs/BUILD_DESKTOP.md`](docs/BUILD_DESKTOP.md) | Building the desktop installer (NativePHP) |
| [`docs/DOCUMENTACAO_TECNICA.md`](docs/DOCUMENTACAO_TECNICA.md) | Architecture and technical reference |
| [`docs/ROTEIRO_EVOLUCAO.md`](docs/ROTEIRO_EVOLUCAO.md) | Project roadmap |
| [`docs/GOOGLE_DRIVE_SETUP.md`](docs/GOOGLE_DRIVE_SETUP.md) | Setting up Google Drive backup |

---

<p align="center">
  <strong>Dub Vulpes</strong> · GPL-3.0 · built by the community, for the community 🦊
</p>
