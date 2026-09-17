import axios from 'axios';
import {router} from '@inertiajs/react';

window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
window.axios.defaults.withCredentials = true;
window.axios.defaults.withXSRFToken = true;

// Sessão expirada durante escritas (401 do middleware auth) ou CSRF vencido
// (419): recarrega a página — o fluxo de login assume a partir daí. A tela de
// login fica fora para não derrubar tentativas de autenticação.
const sessionExpired = (status, url) =>
    window.location.pathname.startsWith('/login') === false
    && (status === 401 || status === 419)
    && typeof url === 'string'
    && url.includes('/login') === false;

axios.interceptors.response.use(
    (response) => response,
    (error) => {
        if (
            axios.isAxiosError(error)
            && sessionExpired(error.response?.status, error.response?.config?.url ?? '')
        ) {
            window.location.reload();
        }

        return Promise.reject(error);
    },
);

// Mesma proteção para as visitas do Inertia (router.post/delete/...): a
// resposta 401 chega como resposta "inválida" (não-Inertia) — cancela o modal
// de erro padrão e recarrega.
router.on('invalid', (event) => {
    const response = event.detail?.response;

    if (sessionExpired(response?.status, response?.config?.url ?? window.location.pathname)) {
        event.preventDefault();
        window.location.reload();
    }
});
