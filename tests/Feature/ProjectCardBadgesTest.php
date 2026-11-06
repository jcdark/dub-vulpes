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
 * Badges dos cards (regra do dono, 06/11/2026):
 * - Card de projeto: total de dublagens (capítulos).
 * - Card de dublagem (capítulo): total de itens da legenda.
 */
class ProjectCardBadgesTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_devolve_o_total_de_dublagens(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);

        // 2 dublagens
        foreach (['Cap A', 'Cap B'] as $name) {
            Chapter::create([
                'project_id' => $project->id, 'name' => $name,
                'original_video_path' => '', 'duration_seconds' => 60,
            ]);
        }

        $response = $this->actingAs($user)->get(route('projects.index'));

        $projects = $response->viewData('page')['props']['projects'];
        $this->assertSame(2, collect($projects)->first(fn ($p) => $p['id'] === $project->id)['dubbings']);
    }

    public function test_show_devolve_itens_de_legenda_por_dublagem(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);

        $chapterA = Chapter::create([
            'project_id' => $project->id, 'name' => 'Cap A',
            'original_video_path' => '', 'duration_seconds' => 60,
        ]);
        $chapterB = Chapter::create([
            'project_id' => $project->id, 'name' => 'Cap B',
            'original_video_path' => '', 'duration_seconds' => 60,
        ]);

        $subtitleA = Track::create(['chapter_id' => $chapterA->id, 'type' => 'subtitle', 'name' => 'Legenda A']);
        $subtitleB = Track::create(['chapter_id' => $chapterB->id, 'type' => 'subtitle', 'name' => 'Legenda B']);
        $audio = Track::create(['chapter_id' => $chapterA->id, 'type' => 'audio', 'name' => 'Locução']);

        // 3 linhas em A + 2 em B; 1 clip de áudio NÃO conta
        foreach ([1.0, 5.0, 9.0] as $start) {
            TrackClip::create(['track_id' => $subtitleA->id, 'start_time' => $start, 'end_time' => $start + 2, 'content' => 'fala']);
        }
        foreach ([2.0, 8.0] as $start) {
            TrackClip::create(['track_id' => $subtitleB->id, 'start_time' => $start, 'end_time' => $start + 2, 'content' => 'fala']);
        }
        TrackClip::create(['track_id' => $audio->id, 'start_time' => 1.0, 'end_time' => 3.0]);

        $response = $this->actingAs($user)->get(route('projects.show', $project));

        $chapters = $response->viewData('page')['props']['chapters'];
        $this->assertSame(3, collect($chapters)->first(fn ($c) => $c['id'] === $chapterA->id)['subtitle_lines']);
        $this->assertSame(2, collect($chapters)->first(fn ($c) => $c['id'] === $chapterB->id)['subtitle_lines']);
    }

    public function test_show_devolve_blocos_de_audio_gerados_por_dublagem(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id, 'name' => 'Cap',
            'original_video_path' => '', 'duration_seconds' => 60,
        ]);

        $audio = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Locução']);
        $subtitle = Track::create(['chapter_id' => $chapter->id, 'type' => 'subtitle', 'name' => 'Legenda']);

        // 2 blocos com áudio pronto + 1 pendente; clip de legenda não conta
        TrackClip::create(['track_id' => $audio->id, 'start_time' => 1.0, 'end_time' => 3.0, 'media_path' => 'audio/a.mp3']);
        TrackClip::create(['track_id' => $audio->id, 'start_time' => 5.0, 'end_time' => 7.0, 'media_path' => 'audio/b.mp3']);
        TrackClip::create(['track_id' => $audio->id, 'start_time' => 9.0, 'end_time' => 11.0]);
        TrackClip::create(['track_id' => $subtitle->id, 'start_time' => 1.0, 'end_time' => 3.0, 'content' => 'fala']);

        $response = $this->actingAs($user)->get(route('projects.show', $project));

        $chapters = $response->viewData('page')['props']['chapters'];
        $this->assertSame(2, collect($chapters)->first(fn ($c) => $c['id'] === $chapter->id)['audio_clips']);
    }

    public function test_dublagem_sem_faixa_de_audio_tem_zero_blocos(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Sem áudio']);
        $chapter = Chapter::create([
            'project_id' => $project->id, 'name' => 'Cap',
            'original_video_path' => '', 'duration_seconds' => 30,
        ]);

        $response = $this->actingAs($user)->get(route('projects.show', $project));

        $chapters = $response->viewData('page')['props']['chapters'];
        $this->assertSame(0, collect($chapters)->first(fn ($c) => $c['id'] === $chapter->id)['audio_clips']);
    }

    public function test_dublagem_sem_legenda_tem_zero(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Sem legenda']);
        $chapter = Chapter::create([
            'project_id' => $project->id, 'name' => 'Cap',
            'original_video_path' => '', 'duration_seconds' => 30,
        ]);
        $audio = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Locução']);
        TrackClip::create(['track_id' => $audio->id, 'start_time' => 1.0, 'end_time' => 3.0]);

        $response = $this->actingAs($user)->get(route('projects.show', $project));

        $chapters = $response->viewData('page')['props']['chapters'];
        $this->assertSame(0, collect($chapters)->first(fn ($c) => $c['id'] === $chapter->id)['subtitle_lines']);
    }
}
