import { exec } from 'child_process';
import { existsSync, readFileSync, writeFileSync } from 'fs';
import { join } from 'path';

const appUrl = process.env.APP_URL;
const appId = process.env.NATIVEPHP_APP_ID;
const appName = process.env.NATIVEPHP_APP_NAME;
const isBuilding = process.env.NATIVEPHP_BUILDING;
const appAuthor = process.env.NATIVEPHP_APP_AUTHOR;
const fileName = process.env.NATIVEPHP_APP_FILENAME;
const appVersion = process.env.NATIVEPHP_APP_VERSION;
const appCopyright = process.env.NATIVEPHP_APP_COPYRIGHT;
const deepLinkProtocol = process.env.NATIVEPHP_DEEPLINK_SCHEME;
const updaterEnabled = process.env.NATIVEPHP_UPDATER_ENABLED === 'true';
const deleteAppDataOnUninstall = process.env.NATIVEPHP_NSIS_DELETE_APP_DATA === 'true';

// Azure signing configuration
const azureEndpoint = process.env.NATIVEPHP_AZURE_ENDPOINT;
const azureCertificateProfileName = process.env.NATIVEPHP_AZURE_CERTIFICATE_PROFILE_NAME;
const azureCodeSigningAccountName = process.env.NATIVEPHP_AZURE_CODE_SIGNING_ACCOUNT_NAME;

// Since we do not copy the php executable here, we only need these for building
const isWindows = process.argv.includes('--win');
const isLinux = process.argv.includes('--linux');
const isDarwin = process.argv.includes('--mac');

let targetOs;

if (isWindows) {
    targetOs = 'win';
}

if (isLinux) {
    targetOs = 'linux';
}

if (isDarwin) {
    targetOs = 'mac';
}

let updaterConfig = {};

try {
    updaterConfig = process.env.NATIVEPHP_UPDATER_CONFIG;
    updaterConfig = JSON.parse(updaterConfig);
} catch {
    updaterConfig = {};
}

if (isBuilding) {
    console.log('  • updater config', updaterConfig);
}

export default {
    appId: appId,
    productName: appName,
    copyright: appCopyright,
    directories: {
        buildResources: 'build',
        output: isBuilding ? join(process.env.APP_PATH, 'nativephp', 'electron', 'dist') : undefined,
    },
    files: [
        '!**/.vscode/*',
        '!src/*',
        '!dist/*',
        '!electron.vite.config.{js,ts,mjs,cjs}',
        '!{.eslintignore,.eslintrc.cjs,.prettierignore,.prettierrc.yaml,dev-app-update.yml,CHANGELOG.md,README.md}',
        '!{.env,.env.*,.npmrc,pnpm-lock.yaml}',
    ],
    beforePack: async (context) => {
        let arch = {
            1: 'x64',
            3: 'arm64',
        }[context.arch];

        if (arch === undefined) {
            console.error('Cannot build PHP for unsupported architecture');
            process.exit(1);
        }

        console.log(`  • building php binary - exec php.js --${targetOs} --${arch}`);
        exec(`node php.js --${targetOs} --${arch}`);

        // O .env do pacote NUNCA é o .env de dev nem "limpado" (o
        // cleanEnvFile do vendor só remove as chaves da lista — o resto de
        // dev vazia: foi assim que DB_PASSWORD e o caminho C:/wamp64 do dev
        // foram públicos nos instaladores 0.2.5/0.2.6). Quem vira o .env do
        // pacote é o .env.example — segredos vazios, nenhum valor da máquina:
        // - sem APP_ENV/APP_DEBUG/APP_KEY/APP_URL (defaults do framework:
        //   production/false; a janela aponta para o servidor interno)
        // - LOG com os defaults que o vendor empurra (stack daily, warning)
        // - NATIVEPHP_* preservados do build em curso (versão/app id/nsis
        //   gravados pelo vendor no build/app/.env) e do example
        // O app a empacotar fica em NATIVEPHP_BUILD_PATH (vendor: vendor/
        // nativephp/desktop/resources/build) e o extraResources leva ele
        // como resources/build do pacote — editar build/app/.env AQUI é
        // editar exatamente o que vai dentro do instalador
        const appDir = join(process.env.NATIVEPHP_BUILD_PATH, 'app');
        const envPath = join(appDir, '.env');
        let examplePath = join(appDir, '.env.example');
        if (!existsSync(examplePath)) {
            examplePath = join(process.env.APP_PATH, '.env.example');
        }
        if (!existsSync(envPath) || !existsSync(examplePath)) {
            // throw (não process.exit): o builder precisa falhar de verdade
            throw new Error('.env/.env.example ausentes no app a empacotar');
        }

        const nuncaEmpacotar = ['APP_ENV', 'APP_KEY', 'APP_DEBUG', 'APP_URL'];
        const reescrever = { LOG_STACK: 'daily', LOG_DAILY_DAYS: '3', LOG_LEVEL: 'warning' };

        const nativos = readFileSync(envPath, 'utf8')
            .split('\n')
            .filter((line) => line.startsWith('NATIVEPHP_'));

        const linhas = readFileSync(examplePath, 'utf8')
            .split('\n')
            .filter((line) => {
                const trimmed = line.trim();
                if (trimmed === '' || trimmed.startsWith('#')) return false;
                if (!line.includes('=')) return false;
                const key = line.split('=')[0].trim();
                return !nuncaEmpacotar.includes(key) && !(key in reescrever);
            });

        Object.entries(reescrever).forEach(([key, value]) => linhas.push(`${key}=${value}`));

        // NATIVEPHP_* do build vence o valor (possivelmente velho) do example
        const finais = linhas.filter((line) => !line.startsWith('NATIVEPHP_'));
        nativos.forEach((line) => finais.push(line));

        writeFileSync(envPath, `${finais.join('\n')}\n`);
        console.log(`  • .env do pacote gerado a partir do .env.example (${finais.length} linhas, sem valores de dev)`);
    },
    afterSign: 'build/notarize.js',
    win: {
        executableName: fileName,
        ...(azureEndpoint && azureCertificateProfileName && azureCodeSigningAccountName
            ? {
                  azureSignOptions: {
                      endpoint: azureEndpoint,
                      certificateProfileName: azureCertificateProfileName,
                      codeSigningAccountName: azureCodeSigningAccountName,
                  },
              }
            : {}),
    },
    nsis: {
        artifactName: appName + '-${version}-setup.${ext}',
        shortcutName: '${productName}',
        uninstallDisplayName: '${productName}',
        createDesktopShortcut: 'always',
        deleteAppDataOnUninstall: deleteAppDataOnUninstall,
        // Assistente completo (docs/BUILD_DESKTOP.md): idioma → Termo+Política
        // → GPL → pasta de instalação. As duas páginas de aceite e a gravação
        // do idioma ficam em build/installer.nsh (nsis.include); os textos em
        // build/ são gerados por scripts/build-installer-assets.py.
        oneClick: false,
        allowToChangeInstallationDirectory: true,
        installerLanguages: ['pt_BR', 'en_US', 'es_ES', 'fr_FR', 'zh_CN'],
        multiLanguageInstaller: true,
        // Sem isto o diálogo de escolha de idioma NÃO aparece (o
        // multiLanguageInstaller sozinho só habilita os textos por idioma)
        displayLanguageSelector: true,
        include: 'build/installer.nsh',
        installerHeader: 'build/installerHeader.bmp',
        installerSidebar: 'build/installerSidebar.bmp',
        uninstallerSidebar: 'build/uninstallerSidebar.bmp',
    },
    protocols: {
        name: deepLinkProtocol,
        schemes: [deepLinkProtocol],
    },
    mac: {
        entitlementsInherit: 'build/entitlements.mac.plist',
        artifactName: appName + '-${version}-${arch}.${ext}',
        extendInfo: {
            NSCameraUsageDescription: "Application requests access to the device's camera.",
            NSMicrophoneUsageDescription: "Application requests access to the device's microphone.",
            NSDocumentsFolderUsageDescription: "Application requests access to the user's Documents folder.",
            NSDownloadsFolderUsageDescription: "Application requests access to the user's Downloads folder.",
        },
    },
    dmg: {
        artifactName: appName + '-${version}-${arch}.${ext}',
    },
    linux: {
        target: ['AppImage', 'deb'],
        maintainer: appUrl,
        category: 'Utility',
    },
    appImage: {
        artifactName: appName + '-${version}.${ext}',
    },
    npmRebuild: false,
    extraMetadata: {
        name: fileName,
        homepage: appUrl,
        version: appVersion,
        author: appAuthor,
    },
    extraResources: [
        {
            from: process.env.NATIVEPHP_BUILD_PATH,
            to: 'build',
            filter: ['**/*', '!{.git}'],
        },
    ],
    extraFiles: [
        {
            from: join(process.env.APP_PATH, 'extras'),
            to: 'extras',
            filter: ['**/*'],
        },
    ],
    ...(updaterEnabled ? { publish: updaterConfig } : {}),
};
