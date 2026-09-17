<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sessão administrativa (Configurações → Usuários, Log Viewer): só entra
 * quem tem o Profile (role) "Admin" do Spatie Permission.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->hasRole('Admin')) {
            abort(403);
        }

        return $next($request);
    }
}
