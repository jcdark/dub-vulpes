<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Recebe erros não tratados do navegador (React/JS) e os registra no log
 * do Laravel — ficam visíveis no Log Viewer. É o que permite diagnosticar
 * "tela branca" causada por exceção no render do frontend.
 */
class ClientErrorController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'stack' => ['nullable', 'string', 'max:8000'],
            'source' => ['nullable', 'string', 'max:500'],
            'line' => ['nullable', 'integer'],
            'url' => ['nullable', 'string', 'max:500'],
        ]);

        Log::error('[client] '.$data['message'], [
            'source' => $data['source'] ?? null,
            'line' => $data['line'] ?? null,
            'url' => $data['url'] ?? null,
            'user_id' => $request->user()?->id,
            'stack' => $data['stack'] ?? null,
        ]);

        return response()->json(['ok' => true]);
    }
}
