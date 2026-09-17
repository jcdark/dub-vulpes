<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Native\Desktop\Facades\App;

/**
 * Fecha o aplicativo desktop (Electron encerra o processo, incluindo os
 * filhos: servidor PHP e worker da fila). Só existe em contexto nativo —
 * no navegador/web é 404, o botão de fechar nem renderiza.
 */
class AppController extends Controller
{
    public function quit(): JsonResponse
    {
        abort_unless(config('nativephp-internal.running'), 404);

        App::quit();

        return response()->json(['ok' => true]);
    }
}
