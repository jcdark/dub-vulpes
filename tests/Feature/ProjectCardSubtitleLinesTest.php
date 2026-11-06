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
 * Badge do card de projeto (regra do dono, 06/11/2026): total de itens da
 * legenda (clips das faixas de legenda, somando os capítulos).
 */
class ProjectCardSubtitleLinesTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_devolve_o_total_de_linhas_de_legenda(): void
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

        $response = $this->actingAs($user)->get(route('projects.index'));

        $projects = $response->viewData('page')['props']['projects'];
        $this->assertSame(5, collect($projects)->first(fn ($p) => $p['id'] === $project->id)['subtitle_lines']);
    }

    public function test_projeto_sem_legenda_tem_zero(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Sem legenda']);
        $chapter = Chapter::create([
            'project_id' => $project->id, 'name' => 'Cap',
            'original_video_path' => '', 'duration_seconds' => 30,
        ]);
        $audio = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Locução']);
        TrackClip::create(['track_id' => $audio->id, 'start_time' => 1.0, 'end_time' => 3.0]);

        $response = $this->actingAs($user)->get(route('projects.index'));

        $projects = $response->viewData('page')['props']['projects'];
        $this->assertSame(0, collect($projects)->first(fn ($p) => $p['id'] === $project->id)['subtitle_lines']);
    }
}
