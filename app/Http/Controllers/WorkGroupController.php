<?php

namespace App\Http\Controllers;

use App\Models\WorkGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Grupos de trabalho: o cadastro acontece no modal da própria tela de
 * criação de usuário (ainda sem sessão) — por isso a rota é guest, com
 * throttle próprio. A lista inicial chega como props do Register; não
 * há rota de listagem.
 */
class WorkGroupController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:' . WorkGroup::class,
        ]);

        $group = WorkGroup::create($validated);

        return response()->json([
            'ok' => true,
            'group' => ['id' => $group->id, 'name' => $group->name],
        ], 201);
    }
}
