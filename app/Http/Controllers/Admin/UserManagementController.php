<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

/**
 * Sessão administrativa de usuários (listar, cadastrar, editar) — acesso
 * restrito ao Profile "Admin" (middleware 'admin' nas rotas).
 */
class UserManagementController extends Controller
{
    public function index(): Response
    {
        Role::firstOrCreate(['name' => 'Admin']);

        return Inertia::render('Admin/Users', [
            'users' => User::query()
                ->with('roles')
                ->orderBy('name')
                ->get()
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'profile' => $user->profile?->name,
                    'email_verified' => $user->email_verified_at !== null,
                    'created_at' => $user->created_at?->toDateTimeString(),
                ]),
            'profiles' => Role::query()->orderBy('name')->pluck('name')->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', Password::defaults()],
            'profile' => ['nullable', 'string', Rule::in($this->availableProfiles())],
        ]);

        // Usuários criados pelo admin já nascem verificados (o app não tem mailer).
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        if (! empty($data['profile'])) {
            $user->assignProfile($data['profile']);
        }

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'user_created');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', Password::defaults()],
            'profile' => ['nullable', 'string', Rule::in($this->availableProfiles())],
        ]);

        // O admin não pode rebaixar a si mesmo e ficar sem acesso à sessão.
        if ($user->is($request->user()) && $user->hasRole('Admin') && ($data['profile'] ?? null) !== 'Admin') {
            throw ValidationException::withMessages([
                'profile' => __('Você não pode remover seu próprio perfil de administrador.'),
            ]);
        }

        $user->update([
            'name' => $data['name'],
            'email' => $data['email'],
            ...($data['password'] !== null && $data['password'] !== '' ? ['password' => $data['password']] : []),
        ]);

        if (! empty($data['profile'])) {
            $user->assignProfile($data['profile']);
        } else {
            $user->syncRoles([]);
        }

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'user_updated');
    }

    /**
     * Perfis disponíveis para atribuição (roles Spatie já criadas).
     *
     * @return array<int, string>
     */
    protected function availableProfiles(): array
    {
        Role::firstOrCreate(['name' => 'Admin']);

        return Role::query()->orderBy('name')->pluck('name')->all();
    }
}
