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
});

/**
 * Turn on the lights for the NativePHP app.
 */
NativePHP.bootstrap(app, defaultIcon, phpBinary, certificate, appPath);
