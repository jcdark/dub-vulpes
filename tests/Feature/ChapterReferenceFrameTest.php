<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Frame do vídeo original do capítulo (chapters.referenceFrame): usado pelo
 * editor para pré-preencher o avatar de uma voz de referência criada a partir
 * de um clip da timeline.
 */
class ChapterReferenceFrameTest extends TestCase
{
    use RefreshDatabase;

    /** MP4 real de 1s gerado com ffmpeg (lavfi testsrc) gravado no disco fake. */
    private function createVideo(User $user, string $relativePath = 'video/teste/ep1.mp4'): Chapter
    {
        Storage::fake('public');
        $project = Project::create(['user_id' => $user->id, 'name' => 'Série Teste']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Episódio 01',
            'original_video_path' => $relativePath,
            'duration_seconds' => 1,
        ]);

        $absolute = Storage::disk('public')->path($relativePath);
        Storage::disk('public')->makeDirectory(dirname($relativePath));
        $process = new Process([
            'ffmpeg', '-y',
            '-f', 'lavfi', '-i', 'testsrc=duration=1:size=320x240:rate=10',
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
            $absolute,
        ]);
        $process->setTimeout(60);
        $process->mustRun();

        return $chapter;
    }

    public function test_captura_frame_jpeg_no_instante_pedido(): void
    {
        $user = User::factory()->create();
        $chapter = $this->createVideo($user);

        $response = $this->actingAs($user)
            ->postJson(route('chapters.referenceFrame', [$chapter->project_id, $chapter->id]), [
                'time' => 0.5,
            ]);

        $response->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        // JPEG começa com os bytes mágicos FF D8
        $this->assertSame("\xFF\xD8", substr((string) $response->getContent(), 0, 2));
    }

    public function test_rejeita_capitulo_sem_video(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Série Teste']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Episódio sem vídeo',
            // coluna NOT NULL: capítulo sem vídeo = string vazia
            'original_video_path' => '',
            'duration_seconds' => 10,
        ]);

        $response = $this->actingAs($user)
            ->postJson(route('chapters.referenceFrame', [$project->id, $chapter->id]), [
                'time' => 1,
            ]);

        $response->assertStatus(422);
    }

    public function test_valida_parametro_time(): void
    {
        $user = User::factory()->create();
        $chapter = $this->createVideo($user);

        $this->actingAs($user)
            ->postJson(route('chapters.referenceFrame', [$chapter->project_id, $chapter->id]), [])
            ->assertStatus(422);

        $this->actingAs($user)
            ->postJson(route('chapters.referenceFrame', [$chapter->project_id, $chapter->id]), [
                'time' => 'não-numérico',
            ])
            ->assertStatus(422);
    }

    public function test_bloqueia_projeto_de_outro_usuario(): void
    {
        $user = User::factory()->create();
        $chapter = $this->createVideo($user);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)
            ->post(route('chapters.referenceFrame', [$chapter->project_id, $chapter->id]), [
                'time' => 0.5,
            ])
            ->assertStatus(403);
    }
}
