import NativePHP from '#plugin';
import { app, BrowserWindow } from 'electron';
import fs from 'fs';
import path from 'path';
import splashLogo from './splash-logo';

// Inherit User's PATH in Process & ChildProcess
import fixPath from 'fix-path';
fixPath();

const buildPath = path.resolve(import.meta.dirname, import.meta.env.MAIN_VITE_NATIVEPHP_BUILD_PATH);
const defaultIcon = path.join(buildPath, 'icon.png');
const certificate = path.join(buildPath, 'cacert.pem');

const executable = process.platform === 'win32' ? 'php.exe' : 'php';
const phpBinary = path.join(buildPath, 'php', executable);
const appPath = path.join(buildPath, 'app');

/**
 * T7 — binários embutidos no pacote na frente do PATH e como env explícita:
 *
 * - resources/bin/ffmpeg (ffmpeg/ffprobe estáticos): o PHP chama 'ffmpeg'
 *   hardcoded em vários pontos e o Python (audio-split.py) lê do PATH — a
 *   env FISHDUB_FFMPEG cobre o AudioProbe;
 * - resources/python-runtime (CPython 3.11 do python-build-standalone): é o
 *   fallback de config('fishdub.python') — FISHDUB_PYTHON nunca viaja no
 *   instalador (cleanup_env_keys).
 *
 * O servidor PHP, o queue worker e qualquer filho herdam: os spawns do
 * plugin (callPhp/ChildProcess) fazem spread de ...process.env.
 */
const appResources = path.join(appPath, 'resources');
const embeddedFfmpegDir = path.join(appResources, 'bin', 'ffmpeg');
const embeddedPythonDir = path.join(appResources, 'python-runtime');

const embeddedExe = (dir, name) =>
    path.join(dir, process.platform === 'win32' ? `${name}.exe` : name);

if (fs.existsSync(embeddedExe(embeddedFfmpegDir, 'ffmpeg'))) {
    process.env.PATH = `${embeddedFfmpegDir}${path.delimiter}${process.env.PATH}`;
    process.env.FISHDUB_FFMPEG = embeddedExe(embeddedFfmpegDir, 'ffmpeg');
    process.env.FISHDUB_FFPROBE = embeddedExe(embeddedFfmpegDir, 'ffprobe');
}

if (fs.existsSync(embeddedExe(embeddedPythonDir, 'python'))) {
    process.env.PATH = `${embeddedPythonDir}${path.delimiter}${process.env.PATH}`;
    process.env.FISHDUB_PYTHON = embeddedExe(embeddedPythonDir, 'python');
}

/**
 * Splash flutuante (estilo Photoshop): retangular sem moldura, fundo cinza
 * escuro e a logo horizontal centralizada. Aparece antes de qualquer coisa
 * (o boot do PHP — storage, migrations, servidor — leva alguns segundos) e
 * fecha quando a janela principal termina de carregar.
 */
function createSplash() {
    const splash = new BrowserWindow({
        width: 640,
        height: 360,
        frame: false,
        resizable: false,
        minimizable: false,
        maximizable: false,
        fullscreenable: false,
        center: true,
        alwaysOnTop: true,
        show: false,
        backgroundColor: '#26282e',
        webPreferences: { contextIsolation: true, nodeIntegration: false },
    });

    const html = `<!doctype html><html><head><meta charset="utf-8"><style>
        html,body{margin:0;width:100%;height:100%;background:#26282e;overflow:hidden}
        body{display:flex;align-items:center;justify-content:center}
        img{max-width:78%;user-select:none;-webkit-user-drag:none}
    </style></head><body><img src="${splashLogo}" alt=""></body></html>`;
    splash.loadURL('data:text/html;charset=utf-8,' + encodeURIComponent(html));
    splash.once('ready-to-show', () => splash.show());

    return splash;
}

/**
 * Fecha a splash quando a PRIMEIRA janela criada pelo plugin (a principal)
 * terminar de carregar — com folga de 500 ms para a transição — e com um
 * teto de 45 s caso algo trave no boot (a splash nunca fica presa na tela).
 */
function hookSplashClose(splash) {
    let closed = false;
    const close = () => {
        if (closed || splash.isDestroyed()) return;
        closed = true;
        splash.destroy();
    };
    const failsafe = setTimeout(close, 45000);

    app.on('browser-window-created', (_event, win) => {
        if (win === splash) return;
        win.webContents.once('did-finish-load', () => {
            setTimeout(() => {
                clearTimeout(failsafe);
                close();
            }, 500);
        });
    });
}

// BrowserWindow só pode ser criada DEPOIS do evento ready do app — criar no
// topo do módulo derruba o main process com
// "Cannot create BrowserWindow before app is ready".
app.whenReady().then(() => {
    hookSplashClose(createSplash());
    hookQuitConfirm();
});

/**
 * Turn on the lights for the NativePHP app.
 */
NativePHP.bootstrap(app, defaultIcon, phpBinary, certificate, appPath);

/**
 * Confirmação de fechamento (pedido do dono): clicar no X não pode fechar o
 * app direto — um modal no design da aplicação pergunta "Fechar o Dub
 * Vulpes?" com Confirmar/Cancelar. O modal é uma BrowserWindow própria
 * (mesmo padrão da splash): sem preload/IPC — os botões trocam o
 * document.title e o main decide no page-title-updated.
 *
 * quitting fica true em app.quit() programático (before-quit): atualização
 * e desligamento do SO NÃO pedem confirmação — só o clique humano no X.
 */
let quitting = false;
let quitModal = null;

app.on('before-quit', () => {
    quitting = true;
});

function showQuitConfirm(parent) {
    if (quitModal) {
        quitModal.focus();

        return;
    }

    const modal = new BrowserWindow({
        width: 440,
        height: 230,
        parent,
        modal: true,
        frame: false,
        resizable: false,
        minimizable: false,
        maximizable: false,
        fullscreenable: false,
        show: false,
        backgroundColor: '#111827',
        webPreferences: { contextIsolation: true, nodeIntegration: false },
    });

    const html = `<!doctype html><html><head><meta charset="utf-8"><style>
        html,body{margin:0;width:100%;height:100%;background:#111827;overflow:hidden;user-select:none}
        .card{display:flex;flex-direction:column;justify-content:space-between;height:100%;padding:22px 26px;box-sizing:border-box;font-family:'Segoe UI',system-ui,sans-serif}
        h1{margin:10px 0 0;font-size:15px;font-weight:600;color:#fff}
        p{margin:8px 0 0;font-size:13px;line-height:1.55;color:#9ca3af}
        .row{display:flex;justify-content:flex-end;gap:10px}
        button{font-family:inherit;font-size:13px;font-weight:600;padding:8px 20px;border-radius:8px;cursor:pointer;border:1px solid transparent}
        .cancel{background:transparent;color:#9ca3af;border-color:#374151}
        .cancel:hover{color:#fff;border-color:#4b5563}
        .confirm{background:#0ea5e9;color:#0c1116}
        .confirm:hover{background:#38bdf8}
        .logo{width:30px;height:auto}
    </style></head><body><div class="card">
        <div>
            <img class="logo" src="${splashLogo}" alt="">
            <h1>Fechar o Dub Vulpes?</h1>
            <p>Deseja realmente fechar a aplicação? Gerações em andamento podem ser interrompidas.</p>
        </div>
        <div class="row">
            <button id="quit-cancel" class="cancel">Cancelar</button>
            <button id="quit-confirm" class="confirm">Fechar</button>
        </div>
    </div>
    <script>
        const decide = (value) => { document.title = 'dubvulpes-quit-' + value; };
        document.getElementById('quit-confirm').addEventListener('click', () => decide('confirm'));
        document.getElementById('quit-cancel').addEventListener('click', () => decide('cancel'));
        window.addEventListener('keydown', (e) => { if (e.key === 'Escape') decide('cancel'); });
    </script></body></html>`;

    modal.loadURL('data:text/html;charset=utf-8,' + encodeURIComponent(html));
    modal.once('ready-to-show', () => modal.show());

    modal.on('page-title-updated', (event, title) => {
        if (title === 'dubvulpes-quit-confirm') {
            event.preventDefault();
            quitting = true;
            modal.destroy();
            quitModal = null;
            parent.close();
        } else if (title === 'dubvulpes-quit-cancel') {
            event.preventDefault();
            modal.destroy();
            quitModal = null;
        }
    });

    modal.on('closed', () => {
        quitModal = null;
    });

    quitModal = modal;
}

function hookQuitConfirm() {
    app.on('browser-window-created', (_event, win) => {
        if (win === quitModal) return;

        win.on('close', (event) => {
            if (quitting) return;
            event.preventDefault();
            showQuitConfirm(win);
        });
    });
}
