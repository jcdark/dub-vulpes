<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProjectDriveTest extends TestCase
{
    use RefreshDatabase;

    private function configureGoogle(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-secret',
            'services.google.drive_scope' => 'https://www.googleapis.com/auth/drive',
        ]);
    }

    public function test_connect_redireciona_ao_consentimento_do_google(): void
    {
        $this->configureGoogle();
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Serie Teste']);

        $response = $this->actingAs($user)
            ->get(route('projects.drive.connect', $project));

        $response->assertRedirect();
        $this->assertStringStartsWith(
            'https://accounts.google.com/o/oauth2/v2/auth',
            (string) $response->headers->get('Location'),
        );
        $this->assertNotNull(session('google_drive.oauth_state'));
        $this->assertSame($project->id, session('google_drive.project_id'));
    }

    public function test_connect_sem_configuracao_volta_com_flash(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Serie Teste']);

        $this->actingAs($user)
            ->get(route('projects.drive.connect', $project))
            ->assertRedirect(route('projects.show', $project))
            ->assertSessionHas('status', 'cloud.not_configured');
    }

    public function test_connect_403_para_projeto_de_outro_usuario(): void
    {
        $this->configureGoogle();
        $user = User::factory()->create();
        $project = Project::create(['user_id' => User::factory()->create()->id, 'name' => 'De Outro']);

        $this->actingAs($user)
            ->get(route('projects.drive.connect', $project))
            ->assertStatus(403);
    }

    public function test_callback_troca_token_cria_pasta_e_vincula_projeto(): void
    {
        $this->configureGoogle();
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Minha Serie']);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'at-123',
                'refresh_token' => 'rt-456',
                'expires_in' => 3600,
            ]),
            // ordem: busca raiz → cria raiz → busca pasta da série → cria
            'https://www.googleapis.com/*' => Http::sequence()
                ->push(['files' => []])
                ->push(['id' => 'fld-root'])
                ->push(['files' => []])
                ->push(['id' => 'fld-projeto']),
        ]);

        $state = 'estado-teste';
        $this->actingAs($user)
            ->withSession(['google_drive.oauth_state' => $state, 'google_drive.project_id' => $project->id])
            ->get(route('cloud.google.callback', ['state' => $state, 'code' => 'cod-123']))
            ->assertRedirect(route('projects.show', $project))
            ->assertSessionHas('status', 'cloud.linked');

        $project->refresh();
        $this->assertSame('fld-projeto', $project->drive_folder_id);
        $this->assertNotNull($project->drive_linked_at);
        $this->assertTrue($project->drive_linked);

        $token = json_decode(
            (string) app(SettingsRepository::class)->get($user, SettingKeys::GOOGLE_DRIVE_TOKEN),
            true,
        );
        $this->assertSame('rt-456', $token['refresh_token']);
    }

    public function test_callback_com_state_invalido_falha(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('cloud.google.callback', ['state' => 'outro', 'code' => 'x']))
            ->assertStatus(422);
    }

    public function test_callback_quando_usuario_nega_consentimento(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Serie Teste']);

        $this->actingAs($user)
            ->withSession(['google_drive.oauth_state' => 's', 'google_drive.project_id' => $project->id])
            ->get(route('cloud.google.callback', ['state' => 's', 'error' => 'access_denied']))
            ->assertRedirect(route('projects.show', $project))
            ->assertSessionHas('status', 'cloud.link_denied');

        $this->assertNull($project->fresh()->drive_folder_id);
    }

    public function test_disconnect_limpa_o_vinculo(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Serie Teste',
            'drive_folder_id' => 'fld-1',
            'drive_linked_at' => now(),
        ]);

        $this->actingAs($user)
            ->post(route('projects.drive.disconnect', $project))
            ->assertRedirect(route('projects.show', $project))
            ->assertSessionHas('status', 'cloud.unlinked');

        $this->assertNull($project->fresh()->drive_folder_id);
    }
}
