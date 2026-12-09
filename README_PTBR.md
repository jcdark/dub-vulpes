<p align="center">
  <a href="README.md">🇺🇸 English</a> · <a href="README_PTBR.md">🇧🇷 Português (Brasil)</a>
</p>

<p align="center">
  <img src="public/images/logo-horizontal.png" alt="Dub Vulpes" width="420">
</p>

<h1 align="center">Dub Vulpes</h1>

<p align="center">
  <strong>Dublagem com IA — 100% local, 100% grátis.</strong><br>
  Transcreva, gere vozes com clonagem, converta timbres e exporte a dublagem completa —
  na sua máquina ou na nuvem, você escolhe.
</p>

<p align="center">
  <img src="https://img.shields.io/badge/vers%C3%A3o-0.2.7-blue" alt="Versão 0.2.7">
  <img src="https://img.shields.io/badge/licen%C3%A7a-GPL--3.0-green" alt="Licença GPL-3.0">
  <img src="https://img.shields.io/badge/plataforma-Windows%20%7C%20Web%20(self--hosted)-lightgrey" alt="Plataformas">
  <img src="https://img.shields.io/badge/idiomas-pt%20%7C%20en%20%7C%20es%20%7C%20fr%20%7C%20zh-orange" alt="Idiomas da interface">
</p>

---

## O que é o Dub Vulpes?

O **Dub Vulpes** é um estúdio de dublagem open-source para vídeos e audiolivros. Ele
cobre o fluxo completo: você importa o vídeo (ou o SRT), o app **transcreve com
diarização**, organiza o conteúdo em um **editor de áudio multi-trilha**, gera as vozes
dubladas por IA (com **clonagem de voz** a partir de um clipe de referência), permite
**converter o timbre** de cada trilha, separa **stems** (música/efeitos/diálogo) e
faz o **mixdown** final em FLAC ou vídeo.

A grande diferença: **você escolhe onde a IA roda**.

- **Modo local** — motores de voz executam na **sua GPU** (Chatterbox, Qwen3, OmniVoice,
  Fish Speech, Drama-3, Seed-VC, WhisperX). Nenhum áudio sai da sua máquina.
- **Modo nuvem** — use sua própria chave de **Fish Audio** ou **ElevenLabs** para quem
  preferir qualidade de serviço gerenciado. As chaves são suas, salvas na sua aplicação.

A interface está disponível em **português, inglês, espanhol, francês e chinês**
(traduzidas por IA — revisões da comunidade são bem-vindas).

### Principais funcionalidades

- 🎬 Projetos → capítulos → trilhas/clipes, com editor multi-trilha estilo DAW (autosave, mover, dividir)
- 📝 Transcrição automática com diarização (**WhisperX**) e importação de SRT
- 🗣️ TTS com **clonagem de voz** por clipe de referência (nuvem ou local)
- 🎭 **Conversão de timbre (STS)** — inclusive com voz de referência por trilha
- ✨ Criação/design de vozes (Qwen3 VoiceDesign, Fish Audio, ElevenLabs)
- 🎚️ Separação de stems (**Demucs** / **MDX** via audio-separator)
- 🔊 Mixdown e exportação (FLAC, áudio, SRT e vídeo)
- 📚 Modo audiolivro (livros → capítulos → áudios ordenados)
- 😊 Biblioteca de emoções e descritores de voz
- ☁️ Backup por projeto no Google Drive (em desenvolvimento)
- 🖥️ App **desktop** para Windows ou **web self-hosted**

---

## Engines e modelos suportados

Todas as engines (nuvem e local) seguem o mesmo contrato interno — a troca é feita em
**Configurações → Engines**, sem código.

### Nuvem (chave de API do próprio usuário)

| Engine | Uso | Modelo | Observação |
|---|---|---|---|
| **Fish Audio** | TTS + clonagem | **S3-Pro / S3-Pro (Free) / S2.1-Pro / S2-Pro / Drama-3** — selecionável nas Configurações | chave salva no app |
| **ElevenLabs** | TTS | `eleven_multilingual_v2` (configurável) | chave por usuário |

### Locais (rodam na sua GPU)

| Engine | Uso | Licença do modelo | Requisito |
|---|---|---|---|
| **Chatterbox Multilingual V3** | TTS (23 idiomas) | MIT | sidecar ai-runner |
| **Qwen3-TTS 0.6B** (+ VoiceDesign 1.7B) | TTS + design de voz | Apache 2.0 | sidecar ai-runner |
| **OmniVoice** | TTS zero-shot (600+ idiomas) | Apache 2.0 | sidecar dedicado |
| **Fish Speech V1 — S1-mini** (~0,5B) | TTS | CC-BY-NC-SA (**uso pessoal**) | servidor próprio |
| **Fish Speech V2 — S2-Pro** (4B) | TTS | modelo oficial | ⚠️ **pendente de desenvolvimento** |
| **Fish Drama-3 — small** (GGUF, TTS expressivo) | TTS | Fish Audio Community (**não comercial** abaixo de US$ 500 mil/ano) | servidor próprio audio.cpp — ~10,5 GB de VRAM (o modelo quantizado cabe numa GPU de 16 GB) |
| **Chatterbox VC** | STS (conversão de timbre) | MIT | sidecar ai-runner |
| **Seed-VC V2** | STS (conversão de timbre) | modelo oficial | sidecar dedicado |

> **Fluxo de instalação:** Seed-VC e OmniVoice instalam automaticamente no primeiro
> uso. O **S1-mini** e o **Drama-3** são de **instalação manual** — um botão
> **Instalar** no cartão do motor em Configurações → Engines baixa tudo com um modal
> de progresso passo a passo (sem terminal).

> **Novos modelos estão por vir.** O Dub Vulpes é um projeto open-source **sem fins
> lucrativos**: novos motores e modelos de voz serão adicionados **aos poucos**, à
> medida que se tornarem viáveis para a comunidade (licença dos pesos, requisitos de
> hardware, qualidade). Sugestões são muito bem-vindas.

### Transcrição e stems (pipeline Python local)

| Tarefa | Ferramenta | Nota |
|---|---|---|
| Transcrição + diarização | **WhisperX** | SRT pronto para dublar |
| Separação de stems | **Demucs** / **MDX** (audio-separator) | música / efeitos / diálogo |

---

## Instalação — Desktop (Windows)

> O Windows é o alvo atual: **versões para Linux e distribuição via Pinokio estão
> planejadas para versões futuras.**

1. Baixe o instalador mais recente em **Releases** (`Dub Vulpes-x.y.z-setup.exe`).
2. Execute o assistente (4 passos): **idioma** → **Termo de Uso + Política de
   Privacidade** → **GPL-3.0** → **pasta de destino**. Não pede administrador
   (instala só para o seu usuário).
3. Na primeira abertura o app prepara tudo sozinho: banco SQLite local migrado,
   servidor PHP embutido e worker de fila — sem terminal, sem banco pra instalar.

**Requisitos**

- Windows 10 ou superior
- GPU NVIDIA atualizada — recomendada para os **motores locais** (ver tabela acima)
- `ffmpeg`/`ffprobe` no PATH para mixdown/exportação de vídeo (o empacotamento do
  FFmpeg está no roteiro do projeto)

**Primeiros passos dentro do app**

- Crie sua conta local (o banco é exclusivo da sua máquina).
- **Configurações → Engines**: cadastre sua chave do Fish Audio/ElevenLabs (modo nuvem).
- **Configurações → Sistema** (ou o modal da primeira abertura): cadastre seu **token
  do Hugging Face** para instalar os motores locais. Se a máquina já tiver um token
  nas variáveis de ambiente (`FISHDUB_HF_TOKEN`, `HF_TOKEN` ou
  `HUGGING_FACE_HUB_TOKEN`), ele é usado automaticamente — o token salvo no app serve
  para especializar o Dub Vulpes e tem precedência.
- Motores locais aparecem como *“runner inativo”* até o runtime Python embutido estar
  disponível (item em desenvolvimento no roteiro) — as engines de nuvem funcionam desde já.

> Instalação silenciosa (roteiros/CI): `setup.exe /S`. O instalador não é assinado
> (projeto comunitário) — o SmartScreen pode pedir confirmação.

---

## Instalação — Web (self-hosted / desenvolvimento)

### Pré-requisitos

- **PHP ≥ 8.3** com extensões `curl`, `pdo_pgsql`/`pdo_sqlite`, `openssl`, `mbstring`,
  `fileinfo`, `dom`, `xml`, `zip`, `gd`
- **Composer 2** e **Node 20+** (22 recomendado)
- **Python 3.10–3.11** no PATH (para a venv dos motores locais)
- **`ffmpeg`/`ffprobe`** no PATH (upload, mixdown, split, geração de áudio)
- **PostgreSQL** (ou SQLite) — as migrations são agnósticas de banco
- CA bundle configurado no `php.ini` (`curl.cainfo`) **ou** `FISH_CA_BUNDLE` no `.env`
  (sem isso as chamadas HTTPS externas falham com erro de certificado)

### Passo a passo

```bash
git clone https://github.com/jcdark/projeto-dub-vulpes.git
cd dub-vulpes

composer install
npm install
cp .env.example .env        # ajuste o banco e as chaves
php artisan key:generate
php artisan migrate

php artisan fish:env            # detecta GPU/hardware e mostra o perfil (não instala nada)
php artisan fish:env --install  # cria a venv Python com o perfil certo (CUDA/DirectML/CPU)

php artisan queue:work        # fila (obrigatória para os jobs) — rode em outro terminal
npm run build                 # assets de produção
php artisan serve             # ou Apache/Nginx apontando para public/
```

Para desenvolvimento com hot reload: `npm run dev` (Vite) junto do `artisan serve`.

### Motores locais adicionais (opcional)

Seed-VC e OmniVoice instalam automaticamente no primeiro uso. O **S1-mini** e o
**Drama-3** são instalados pelo **botão Instalar** no cartão deles em Configurações →
Engines — ou, pelo terminal:

```bash
php artisan fish:engines --install=fish-speech --weights=v1   # S1-mini (roda em 12 GB)
# Fish Speech V2 (S2-Pro): pendente de desenvolvimento
php artisan fish:engines --install=seed-vc                    # Seed-VC V2 (STS)
php artisan fish:engines                                      # relatório do instalado
```

Cada motor ganha clone e venv próprios em `engines/` e sobe automaticamente quando um
job precisa dele — dia a dia sem terminal.

---

## Hardware

| Perfil | Requisito | O que roda acelerado |
|---|---|---|
| **CUDA** (recomendado) | NVIDIA, driver ≥ 12.4 | tudo: TTS/STS locais, WhisperX (`float16`), stems |
| **DirectML** | AMD/Intel | stems MDX; resto em CPU |
| **CPU** | qualquer máquina | tudo roda (`int8`), porém mais lento |

**Pronto para GPU dupla:** o sistema está preparado para usar **duas placas de vídeo
em paralelo** — você escolhe a GPU **Prioritária** e a de **Apoio** (Configurações →
Hardware) e os modelos são carregados em placas separadas conforme a VRAM disponível,
com fallback automático. As placas são casadas pelo **nome** (a ordem do `nvidia-smi`
pode divergir do torch), então a atribuição fica estável entre reboots.

Referência prática: uma **RTX 3060 12 GB** roda S1-mini, Chatterbox, Qwen3-TTS,
OmniVoice, WhisperX e separação de stems com folga. O **Drama-3 small** (GGUF
~10,5 GB) cabe inteiro numa GPU de **16 GB**. O **S2-Pro (4B)** pede **≥ 24 GB de
VRAM**. As vozes locais escolhem a GPU sozinhas (política de GPU prioritária + apoio,
com fallback automático por VRAM).

---

## Licença

O **código-fonte** do Dub Vulpes é distribuído sob a
**GNU General Public License v3.0 (GPL-3.0)** — software livre, **gratuito para
sempre**: usar, estudar, modificar e redistribuir são liberdades garantidas pela
licença (o texto oficial está no arquivo [`LICENSE`](LICENSE)).

**Atenção aos pesos dos modelos**: cada motor de IA carrega a licença do projeto que o
mantém — **Chatterbox** (MIT), **Qwen3-TTS** e **OmniVoice** (Apache 2.0) são
permissivas; os pesos do **Fish Speech V1 (S1-mini)** são **CC-BY-NC-SA** (**uso
pessoal/não comercial**) e o **Drama-3** usa a **Fish Audio Community License**
(gratuito para uso não comercial; uso comercial limitado abaixo de US$ 500 mil/ano).
Os pesos não fazem parte deste repositório: são baixados das fontes oficiais na
primeira carga, sob as respectivas licenças.

O **Termo de Uso** e a **Política de Privacidade** estão em [`docs/`](docs/)
(revisão jurídica em andamento).

---

## Apoiar o projeto

Dub Vulpes é um **projeto comunitário, sem empresa por trás**: sem CNPJ, sem
assinatura, **gratuito para sempre** — a filosofia é 100% local e liberdade do usuário.

Você pode apoiar de várias formas:

- ⭐ **Usando e divulgando** — feedback de uso real é o que mais ajuda
- 🐞 **Reportando issues** — bugs, hardware variado, sugestões de melhoria
- 💻 **Contribuindo com código** — PRs são bem-vindos (correções, motores novos,
  traduções das 5 línguas da interface)
- 💰 **Apoio financeiro voluntário** — doações são processadas exclusivamente por
  plataformas externas (ex.: GitHub Sponsors, Ko-fi, Apoia.se); o canal oficial está
  sendo definido e será anunciado aqui

---

## Documentação

| Doc | Conteúdo |
|---|---|
| [`docs/INSTALACAO.md`](docs/INSTALACAO.md) | Ambiente de desenvolvimento completo |
| [`docs/ENGINES.md`](docs/ENGINES.md) | Engines de voz: contratos, instalação e operação |
| [`docs/BUILD_DESKTOP.md`](docs/BUILD_DESKTOP.md) | Compilando o instalador desktop (NativePHP) |
| [`docs/DOCUMENTACAO_TECNICA.md`](docs/DOCUMENTACAO_TECNICA.md) | Arquitetura e referência técnica |
| [`docs/ROTEIRO_EVOLUCAO.md`](docs/ROTEIRO_EVOLUCAO.md) | Roteiro de evolução do projeto |
| [`docs/GOOGLE_DRIVE_SETUP.md`](docs/GOOGLE_DRIVE_SETUP.md) | Configurando o backup no Google Drive |

---

<p align="center">
  <strong>Dub Vulpes</strong> · GPL-3.0 · feito pela comunidade, para a comunidade 🦊
</p>
