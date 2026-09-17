<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Escritas (POST/PATCH/DELETE) com a sessão expirada devem receber 401 JSON
 * imediatamente — um redirect para /login faria o cliente reenviar o pedido
 * com o mesmo método na URI de login (MethodNotAllowedHttpException).
 */
class ExpiredSessionWriteTest extends TestCase
{
    use RefreshDatabase;

    public function test_escrita_de_guest_recebe_401_json(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);
        $track = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Locução']);
        $clip = TrackClip::create([
            'track_id' => $track->id,
            'start_time' => 0,
            'end_time' => 1,
            'content' => 'Olá',
        ]);

        // Simula o request do Inertia (Accept text/html + X-Inertia + XHR)
        $this->delete(
            route('clips.destroy', [$project, $chapter, $track, $clip]),
            [],
            [
                'Accept' => 'text/html, application/xhtml+xml',
                'X-Requested-With' => 'XMLHttpRequest',
                'X-Inertia' => 'true',
            ],
        )->assertUnauthorized()->assertJson([
            'message' => 'Sua sessão expirou. Recarregue a página para entrar novamente.',
        ]);

        $this->assertDatabaseHas('track_clips', ['id' => $clip->id]);
    }

    public function test_navegacao_de_guest_continua_redirecionando_para_login(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);

        $this->get(route('editor.show', [$project, $chapter]))
            ->assertRedirect(route('login'));
    }
}
