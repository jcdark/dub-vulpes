import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import fs from 'node:fs';

// Usa o mesmo certificado do vhost HTTPS do WAMP, evitando
// uma segunda exceção de segurança no browser para a porta 5173.
const httpsConfig = fs.existsSync('./dev-certs-server.crt')
    ? {
          key: fs.readFileSync('./dev-certs-server.key'),
          cert: fs.readFileSync('./dev-certs-server.crt'),
      }
    : true; // fallback: certificado auto-gerado do Vite

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.jsx',
            refresh: true,
        }),
        react(),
    ],
    server: {
        // host: true escuta em IPv4 E IPv6; origin diz ao laravel-vite-plugin
        // qual URL escrever no public/hot (com host:true ele escreveria
        // https://[::]:5173, URL que o browser não conecta — tela branca).
        // O hostname do origin é o que casa com o certificado do vhost.
        host: true,
        origin: 'https://deve.fishdub.com.br:5173',
        https: httpsConfig,
        // Sem isto o Vite 8 responde o CORS com o endereço DELE
        // (https://deve.fishdub.com.br:5173) e o browser bloqueia os
        // módulos: a página vive no origin https://deve.fishdub.com.br
        // (443) e os scripts no :5173 — origins diferentes.
        cors: {
            origin: ['https://deve.fishdub.com.br', /^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/],
        },
    },
});
