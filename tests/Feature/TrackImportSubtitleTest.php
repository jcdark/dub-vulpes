<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Import de legenda (SRT/ASS/SSA) numa faixa de legenda: regressão do
 * "não está importando" — a regra mimes antigamente reprovava SRTs com BOM
 * (finfo detecta application/octet-stream) e o front não mostrava o erro.
 * O gate correto é a extensão original do arquivo; o parser trata o BOM.
 */
class TrackImportSubtitleTest extends TestCase
{
    use RefreshDatabase;

    private function setupTrack(): array
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);
        $track = Track::create([
            'chapter_id' => $chapter->id,
            'type' => 'subtitle',
            'name' => 'Nova Legenda',
        ]);

        return [$user, $project, $chapter, $track];
    }

    private function srtComBom(): string
    {
        return "\xEF\xBB\xBF1\n00:00:00,000 --> 00:00:01,030\nEu vim para pôr um fim nisto.\n"
            ."\n2\n00:00:03,030 --> 00:00:04,550\nNão irei.\n";
    }

    public function test_importa_srt_com_bom_e_mime_desconhecido(): void
    {
        Storage::fake('public');
        [$user, $project, $chapter, $track] = $this->setupTrack();

        // createWithContent: o fininfo lê o conteúdo real (BOM) e detecta
        // application/octet-stream — exatamente o cenário do upload real
        $file = UploadedFile::fake()->createWithContent('Alucard.srt', $this->srtComBom());

        $response = $this->actingAs($user)
            ->post(route('tracks.importSubtitle', [$project, $chapter, $track]), [
                'subtitle' => $file,
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();

        $contents = $track->clips()->orderBy('start_time')->pluck('content');
        $this->assertCount(2, $contents);
        $this->assertSame('Eu vim para pôr um fim nisto.', $contents[0]);
        $this->assertSame('Não irei.', $contents[1]);
    }

    public function test_import_substitui_clips_existentes(): void
    {
        Storage::fake('public');
        [$user, $project, $chapter, $track] = $this->setupTrack();

        $track->clips()->create(['start_time' => 10, 'end_time' => 12, 'content' => 'Antigo']);
        $file = UploadedFile::fake()->createWithContent('novo.srt', $this->srtComBom());

        $this->actingAs($user)
            ->post(route('tracks.importSubtitle', [$project, $chapter, $track]), [
                'subtitle' => $file,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $track->clips()->count());
        $this->assertNull($track->clips()->where('content', 'Antigo')->first());
    }

    public function test_rejeita_extensao_nao_suportada(): void
    {
        Storage::fake('public');
        [$user, $project, $chapter, $track] = $this->setupTrack();

        $file = UploadedFile::fake()->createWithContent('dados.json', '{"a":1}');

        $this->actingAs($user)
            ->post(route('tracks.importSubtitle', [$project, $chapter, $track]), [
                'subtitle' => $file,
            ])
            ->assertSessionHasErrors('subtitle');

        $this->assertSame(0, $track->clips()->count());
    }
}
