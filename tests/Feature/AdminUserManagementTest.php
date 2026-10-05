<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WorkGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function adminUser(): User
    {
        $user = User::factory()->create(['name' => 'Zeca Admin']);

        $user->assignProfile(Role::firstOrCreate(['name' => 'Admin']));

        return $user;
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.users.index'))->assertRedirect(route('login'));
    }

    public function test_non_admin_gets_forbidden(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.users.index'))
            ->assertForbidden();
    }

    public function test_admin_can_list_users(): void
    {
        $admin = $this->adminUser();
        User::factory()->create(['name' => 'Ana Teste']);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Users')
            ->has('users', 2)
            ->where('users.0.name', 'Ana Teste') // ordenado por nome
            ->where('users.1.name', 'Zeca Admin')
            ->where('users.1.profile', 'Admin')
        );
    }

    public function test_admin_can_create_user(): void
    {
        $admin = $this->adminUser();
        Role::firstOrCreate(['name' => 'Editor']);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Novo Usuario',
            'email' => 'novo@fishdub.local',
            'password' => 'password',
            'profile' => 'Editor',
        ]);

        $response->assertRedirect(route('admin.users.index'));

        $user = User::query()->where('email', 'novo@fishdub.local')->first();
        $this->assertNotNull($user);
        // criado pelo admin: já nasce verificado e com o perfil escolhido
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('Editor'));
        $this->assertEquals('user_created', $response->getSession()->get('status'));
    }

    public function test_admin_can_update_user_without_changing_password(): void
    {
        $admin = $this->adminUser();
        $target = User::factory()->create();

        $response = $this->actingAs($admin)->patch(route('admin.users.update', ['user' => $target->id]), [
            'name' => 'Renomeado',
            'email' => $target->email,
            'password' => '',
            'profile' => 'Admin',
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $this->assertSame('Renomeado', $target->fresh()->name);
        $this->assertTrue($target->fresh()->hasRole('Admin'));

        // senha em branco no form = senha original mantida
        $this->assertCredentials(['email' => $target->email, 'password' => 'password']);
    }

    public function test_admin_cannot_demote_self(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin)->patch(route('admin.users.update', ['user' => $admin->id]), [
            'name' => $admin->name,
            'email' => $admin->email,
            'password' => '',
            'profile' => '',
        ]);

        $response->assertSessionHasErrors('profile');
        $this->assertTrue($admin->fresh()->hasRole('Admin'));
    }

    public function test_first_registered_user_becomes_admin(): void
    {
        // O grupo de trabalho é obrigatório no cadastro (decisão do dono).
        $group = WorkGroup::create(['name' => 'Dub Principal']);

        $this->post('/register', [
            'name' => 'Dono',
            'email' => 'dono@fishdub.local',
            'password' => 'password',
            'password_confirmation' => 'password',
            'work_group_id' => $group->id,
        ]);

        $user = User::query()->where('email', 'dono@fishdub.local')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->hasRole('Admin'));
        $this->assertSame($group->id, $user->work_group_id);
    }

    public function test_second_registered_user_is_not_admin(): void
    {
        User::factory()->create();
        $group = WorkGroup::create(['name' => 'Dub Apoio']);

        $this->post('/register', [
            'name' => 'Segundo',
            'email' => 'segundo@fishdub.local',
            'password' => 'password',
            'password_confirmation' => 'password',
            'work_group_id' => $group->id,
        ]);

        $user = User::query()->where('email', 'segundo@fishdub.local')->first();
        $this->assertFalse($user->hasRole('Admin'));
    }

    public function test_log_viewer_requires_admin(): void
    {
        $this->get('/log-viewer')->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())
            ->get('/log-viewer')
            ->assertForbidden();

        // o pacote aborta 403 em produção sem gate viewLogViewer DEFINIDO —
        // reproduzir o contexto do desktop aqui, senão o teste passa só em testing
        config(['app.env' => 'production']);

        $this->actingAs($this->adminUser())
            ->get('/log-viewer')
            ->assertOk();

        // a API interna da UI também precisa passar (sesão via grupo web)
        $this->get('/log-viewer/api/logs')->assertOk();
    }

    public function test_client_errors_are_logged(): void
    {
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn (string $message, array $context) => str_starts_with($message, '[client] Missing required parameter'));

        $this->postJson(route('clientErrors.store'), [
            'message' => 'Missing required parameter [project]',
            'stack' => "Error: Missing required parameter\n    at Dashboard.tsx:249",
            'url' => 'http://127.0.0.1:8100/',
        ])->assertOk()->assertJson(['ok' => true]);
    }
}
