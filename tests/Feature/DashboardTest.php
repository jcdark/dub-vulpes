<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\ReferenceVoice;
use App\Models\Track;
use App\Models\User;
use App\Models\Voice;
use App\Services\Tts\TtsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Dashboard: último projeto editado (com capítulo e vozes usadas), últimas
 * vozes de referência e lista de motores com estado de carga.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_envia_ultimo_projeto_vozes_e_motores(): void
    {
        Http::fake(); // status dos motores sem rede real

        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Filme X',
            'description' => 'Dublagem completa',
        ]);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Episódio 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);
        $voice = Voice::forceCreate(['user_id' => $user->id, 'name' => 'Locutor']);
        Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Narração', 'voice_id' => $voice->id]);
        ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Ref', 'audio_path' => 'referencias/a.wav']);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('lastProject.name', 'Filme X')
                ->where('lastProject.chapter.name', 'Episódio 1')
                ->has('lastProject.voices', 1)
                ->has('referenceVoices', 1)
                ->etc());
    }

    public function test_qwen3_esta_registrado_como_engine_tts_local(): void
    {
        $engines = app(TtsManager::class)->available();

        $qwen3 = collect($engines)->firstWhere('id', 'qwen3');
        $this->assertNotNull($qwen3);
        $this->assertSame('local', $qwen3['kind']);
    }

    public function test_omnivoice_esta_registrado_como_engine_tts_local(): void
    {
        $engines = app(TtsManager::class)->available();

        $omnivoice = collect($engines)->firstWhere('id', 'omnivoice');
        $this->assertNotNull($omnivoice);
        $this->assertSame('local', $omnivoice['kind']);
        $this->assertSame('OmniVoice', $omnivoice['label']);
    }
}
