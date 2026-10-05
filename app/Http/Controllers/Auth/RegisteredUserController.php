<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkGroup;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): Response
    {
        // Grupos de trabalho: o cadastro é obrigatório e o grupo pode ser
        // criado na hora pelo modal da própria tela — a lista inicial vem
        // nas props (não há rota de listagem).
        return Inertia::render('Auth/Register', [
            'workGroups' => WorkGroup::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'work_group_id' => ['required', 'integer', 'exists:work_groups,id'],
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'work_group_id' => $request->integer('work_group_id'),
        ]);

        // No desktop não há mailer: sem isso o middleware 'verified' da home
        // ('/') viraria um beco sem saída ("verifique seu e-mail" que nunca chega).
        if (config('nativephp-internal.running')) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        // O primeiro usuário de uma instalação nova (ex.: desktop) é o dono:
        // já nasce Admin para não ficar sem acesso à sessão administrativa.
        if (User::count() === 1) {
            $user->assignProfile(Role::firstOrCreate(['name' => 'Admin']));
        }

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }
}
