<?php

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\Authenticate as BaseAuthenticate;
use Illuminate\Http\Request;

class Authenticate extends BaseAuthenticate
{
    /**
     * Sessão expirada: escritas (POST/PUT/PATCH/DELETE) recebem 401 JSON na
     * hora — um redirect para o login faria o cliente reenviar o pedido com
     * o mesmo método na URI /login (MethodNotAllowedHttpException). Somente
     * navegações (GET/HEAD) seguem o fluxo normal de redirect.
     */
    protected function redirectTo(Request $request): ?string
    {
        if (! $request->isMethodSafe()) {
            abort(response()->json([
                'message' => 'Sua sessão expirou. Recarregue a página para entrar novamente.',
            ], 401));
        }

        return route('login');
    }
}
