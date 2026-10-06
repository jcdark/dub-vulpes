#!/usr/bin/env python
"""Gera os assets do instalador NSIS (Dub Vulpes) a partir da marca em public/images.

Saídas (todas idempotentes — rodar sempre que a marca mudar):
  public/icon.ico                       — ícone do app/instalador a partir de images/icone-app.png
  public/icon.png                       — cópia do icone-app.png (convenção do NativePHP, installIcon())
  nativephp/electron/build/terms_pt.txt — Termo de Uso + Política (docs/) em texto plano
  nativephp/electron/build/gpl_en.txt / gpl_pt.txt — GPL-3.0 (NUNCA usar o
      prefixo license_/eula_: o electron-builder detecta e gera o macro
      licensePage dele, colidindo com o do build/installer.nsh)
  nativephp/electron/build/installerSidebar.bmp / uninstallerSidebar.bmp — 164x314 com logo.png

Uso: .venv-fishdub/Scripts/python.exe scripts/build-installer-assets.py
"""
import html.parser
import io
import re
import shutil
import urllib.request
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parent.parent
BUILD = ROOT / 'nativephp' / 'electron' / 'build'
IMAGES = ROOT / 'public' / 'images'
DOCS = ROOT / 'docs'


def make_icons() -> None:
    src = Image.open(IMAGES / 'icone-app.png').convert('RGBA')
    src.save(ROOT / 'public' / 'icon.png')
    src.save(
        ROOT / 'public' / 'icon.ico',
        format='ICO',
        sizes=[(16, 16), (24, 24), (32, 32), (48, 48), (64, 64), (128, 128), (256, 256)],
    )
    print('icones: public/icon.ico + public/icon.png')


def make_wizard_bitmaps() -> None:
    # Sidebar do assistente (licença/diretório/fim): 164x314; header da página
    # "Instalando": 150x57. Sem o header.bmp o NSIS mostra o ícone do app.
    logo = Image.open(IMAGES / 'logo.png').convert('RGBA')

    W, H = 164, 314
    bg = Image.new('RGB', (W, H), (11, 18, 32))  # #0B1220 — fundo da marca
    scale = min(140 / logo.width, (H // 3) / logo.height)
    sized = logo.resize((max(1, int(logo.width * scale)), max(1, int(logo.height * scale))), Image.LANCZOS)
    bg.paste(sized, ((W - sized.width) // 2, (H - sized.height) // 2), sized)
    for name in ('installerSidebar.bmp', 'uninstallerSidebar.bmp'):
        bg.save(BUILD / name, format='BMP')

    HW, HH = 150, 57
    header = Image.new('RGB', (HW, HH), (255, 255, 255))
    scale = min((HW - 16) / logo.width, (HH - 6) / logo.height)
    sized = logo.resize((max(1, int(logo.width * scale)), max(1, int(logo.height * scale))), Image.LANCZOS)
    header.paste(sized, ((HW - sized.width) // 2, (HH - sized.height) // 2), sized)
    header.save(BUILD / 'installerHeader.bmp', format='BMP')
    print('bitmaps do assistente: installerSidebar/uninstallerSidebar/installerHeader.bmp')


def md_to_text(md: str) -> str:
    # Remove os callouts meta do documento-modelo (blocos de linhas ">" que
    # são notas editoriais para o dono, não conteúdo para o usuário final)
    lines = md.splitlines()
    cleaned: list[str] = []
    skip_blockquote = False
    for i, line in enumerate(lines):
        stripped = line.lstrip()
        if stripped.startswith('>'):
            # só descarta bloco de citação ANTES da primeira seção real (## )
            if not skip_blockquote and not any(l.startswith('## ') for l in lines[i:]):
                break
            skip_blockquote = True
            continue
        cleaned.append(line)
    md = '\n'.join(cleaned)
    md = re.sub(r'!\[[^\]]*\]\([^)]*\)', '', md)          # imagens
    md = re.sub(r'\[([^\]]+)\]\([^)]*\)', r'\1', md)       # links → texto
    md = re.sub(r'\*\*([^*]+)\*\*', r'\1', md)             # bold
    md = re.sub(r'(?m)^#{1,6}\s+', '', md)                 # headings
    # 44: a caixa de licença do NSIS usa fonte proporcional — separadores
    # mais largos quebram a linha na tela do instalador (e '=' é glifo
    # largo: cabe menos que o título de 61 chars).
    md = re.sub(r'(?m)^---+\s*$', '-' * 44, md)            # hr
    md = re.sub(r'\|', '  ', md)                            # tabelas → colunas
    return md.strip() + '\n'


def _nlf_bytes(text: str) -> bytes:
    """UTF-8 COM BOM: o makensis Unicode lê LicenseData sem BOM como ANSI e
    os acentos viram mojibake na tela de licença."""
    return b'\xef\xbb\xbf' + text.replace('\n', '\r\n').encode('utf-8')


def make_terms() -> None:
    termo = md_to_text((DOCS / 'TERMO_DE_USO.md').read_text(encoding='utf-8'))
    politica = md_to_text((DOCS / 'POLITICA_DE_PRIVACIDADE.md').read_text(encoding='utf-8'))
    # 44: cabe na caixa de licença sem quebrar (ver md_to_text acima)
    sep = '=' * 44
    combined = (
        'TERMO DE USO E POLÍTICA DE PRIVACIDADE — DUB VULPES (fishDub)\n\n'
        'Leia com atenção os DOIS documentos abaixo antes de aceitar.\n\n'
        f'{sep}\nDOCUMENTO 1 DE 2 — TERMO DE USO E LICENÇA\n{sep}\n\n'
        f'{termo}\n\n'
        f'{sep}\nDOCUMENTO 2 DE 2 — POLÍTICA DE PRIVACIDADE\n{sep}\n\n'
        f'{politica}'
    )
    (BUILD / 'terms_pt.txt').write_bytes(_nlf_bytes(combined))
    print(f'terms_pt.txt: {len(combined)} chars')


class GnuContentText(html.parser.HTMLParser):
    """Extrai o texto de <div id="content"> de uma página do gnu.org."""

    def __init__(self) -> None:
        super().__init__()
        self.depth = 0
        self.active = False
        self.parts: list[str] = []
        self.skip = 0

    def handle_starttag(self, tag: str, attrs: list) -> None:
        if tag in ('script', 'style', 'nav', 'header', 'footer'):
            self.skip += 1
            return
        if self.skip:
            return
        if self.active:
            self.depth += 1
            if tag in ('p', 'h1', 'h2', 'h3', 'li', 'div', 'blockquote', 'hr'):
                self.parts.append('\n')
        elif any(k == 'id' and v == 'content' for k, v in attrs):
            self.active = True
            self.depth = 1

    def handle_endtag(self, tag: str) -> None:
        if tag in ('script', 'style', 'nav', 'header', 'footer'):
            self.skip = max(0, self.skip - 1)
            return
        if not self.active or self.skip:
            return
        if tag in ('p', 'h1', 'h2', 'h3', 'li', 'blockquote'):
            self.parts.append('\n')
        if tag == 'div':
            self.depth -= 1
            if self.depth <= 0:
                self.active = False

    def handle_data(self, data: str) -> None:
        if self.active and not self.skip:
            self.parts.append(data)


def _gnu(path: str) -> str:
    req = urllib.request.Request(
        f'https://www.gnu.org{path}',
        headers={'User-Agent': 'Mozilla/5.0 (fishDub installer assets)'},
    )
    return urllib.request.urlopen(req, timeout=30).read().decode('utf-8', 'replace')


def make_licenses() -> None:
    gpl_en = _gnu('/licenses/gpl-3.0.txt')

    # Tradução não oficial pt-BR do gnu.org (o texto legal é o inglês; o
    # instalador avisa isso na tela)
    page = _gnu('/licenses/gpl-3.0.pt-br.html')
    parser = GnuContentText()
    parser.feed(page)
    text = re.sub(r'\n{3,}', '\n\n', ''.join(parser.parts)).strip()
    text = re.sub(r'[ \t]+', ' ', text)
    header = (
        'AVISO: Esta é uma tradução NÃO OFICIAL da GNU GPL-3.0 para o '
        'português. O texto legal válido é o original em inglês '
        '(exibido ao selecionar English no instalador; também em '
        'license_en.txt dentro da pasta de instalação).\n\n'
    )
    if len(text) < 10000 or 'GNU GENERAL PUBLIC LICENSE' not in text.upper():
        # Extração falhou → cai para o inglês com o aviso em pt
        print('AVISO: tradução pt-BR da GPL indisponível; usando o texto em inglês')
        text = ''
        (BUILD / 'gpl_pt.txt').write_bytes(
            _nlf_bytes('AVISO: Tradução pt-BR indisponível — texto legal em inglês.\n\n' + gpl_en)
        )
    else:
        (BUILD / 'gpl_pt.txt').write_bytes(_nlf_bytes(header + text))
        print(f'gpl_pt.txt: {len(text)} chars (tradução gnu.org)')

    (BUILD / 'gpl_en.txt').write_bytes(_nlf_bytes(gpl_en))
    print('gpl_en.txt: GPL-3.0 oficial')


def make_splash_module() -> None:
    """Logo horizontal embutida (data URL) para a splash flutuante do Electron.

    Gerar como módulo JS em vez de asset do bundler: electron-vite só emite
    arquivos para assets importados com config extra — módulo gerado é
    imune a isso e funciona igual no dev e no build.
    """
    import base64

    data = base64.b64encode((IMAGES / 'logo-horizontal.png').read_bytes()).decode('ascii')
    out = ROOT / 'nativephp' / 'electron' / 'src' / 'main' / 'splash-logo.js'
    out.write_text(
        '// GERADO por scripts/build-installer-assets.py — não editar à mão.\n'
        '// Logo horizontal em data URL para a splash flutuante (frameless).\n'
        f'export default "data:image/png;base64,{data}";\n',
        encoding='utf-8',
    )
    print(f'splash-logo.js: {out.name} ({len(data) // 1024} KB base64)')


if __name__ == '__main__':
    BUILD.mkdir(parents=True, exist_ok=True)
    make_icons()
    make_wizard_bitmaps()
    make_terms()
    make_licenses()
    make_splash_module()
    print('OK — assets do instalador gerados')
