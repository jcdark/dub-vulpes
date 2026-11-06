<?php

namespace Tests\Feature;

use App\Jobs\ExportTrackAudio;
use App\Models\Chapter;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\TrackExport;
use App\Models\User;
use App\Support\MediaCodecs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Diálogo "Salvar áudio" do editor (regra do dono, 06/11/2026): a
 * exportação aceita formato/codec/kHz/kbps/bits, persiste as opções e a
 * cache só reaproveita quando as opções são iguais.
 */
class AudioExportDialogTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Project, Chapter, Track} */
    private function seedTrack(): array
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
        TrackClip::create([
            'track_id' => $track->id,
            'start_time' => 1.0,
            'end_time' => 4.0,
            'content' => 'Olá',
            'media_path' => 'projects/1/chapters/1/audio/a.mp3',
        ]);

        return [$user, $project, $chapter, $track];
    }

    public function test_audio_export_options_normaliza_entradas_invalidas(): void
    {
        $options = MediaCodecs::audioExportOptions([
            'format' => 'ogg', // fora do catálogo
            'sample_rate' => 22050, // fora da lista
            'bitrate' => '64k', // fora da lista
        ]);
        $this->assertSame('flac', $options['format']);
        $this->assertSame('flac', $options['codec']);
        $this->assertSame(48000, $options['sample_rate']);
        $this->assertSame('192k', $options['bitrate']);
        $this->assertSame('flac', $options['ext']);
    }

    public function test_mka_aceita_codec_escolhido_e_clampa_opus(): void
    {
        $options = MediaCodecs::audioExportOptions([
            'format' => 'mka', 'codec' => 'opus', 'sample_rate' => 96000,
        ]);
        $this->assertSame('opus', $options['codec']);
        $this->assertSame('mka', $options['ext']);
        // libopus só aceita 16/24/48 kHz
        $this->assertSame(48000, $options['sample_rate']);

        $options = MediaCodecs::audioExportOptions([
            'format' => 'mka', 'codec' => 'flac', 'sample_rate' => 44100,
        ]);
        $this->assertSame('flac', $options['codec']);
        $this->assertSame(44100, $options['sample_rate']);
    }

    public function test_export_audio_persiste_as_opcoes_escolhidas(): void
    {
        Queue::fake();
        [$user, $project, $chapter, $track] = $this->seedTrack();

        $this->actingAs($user)
            ->getJson(route('tracks.exportAudio', [$project, $chapter, $track])
                .'?format=mp3&sample_rate=44100&bitrate=320k')
            ->assertOk();

        Queue::assertPushed(ExportTrackAudio::class);

        $export = TrackExport::first();
        $this->assertNotNull($export);
        $this->assertSame('mp3', $export->options['format']);
        $this->assertSame('mp3', $export->options['codec']);
        $this->assertSame(44100, $export->options['sample_rate']);
        $this->assertSame('320k', $export->options['bitrate']);
        $this->assertSame('mp3', $export->options['ext']);
    }

    public function test_cache_só_reaproveita_com_as_mesmas_opcoes(): void
    {
        Queue::fake();
        [$user, $project, $chapter, $track] = $this->seedTrack();
        $track->updated_at = now()->subMinutes(5);
        $track->save();

        $options = MediaCodecs::audioExportOptions(['format' => 'mp3', 'bitrate' => '320k']);
        TrackExport::create([
            'track_id' => $track->id,
            'user_id' => $user->id,
            'status' => 'ready',
            'file_path' => 'exports/pronto.mp3',
            'options' => $options,
            'created_at' => now(),
        ]);

        // Mesmas opções → reaproveita (sem export nova)
        $same = $this->actingAs($user)
            ->getJson(route('tracks.exportAudio', [$project, $chapter, $track])
                .'?format=mp3&bitrate=320k')
            ->assertOk()
            ->json();

        $this->assertSame('ready', $same['status']);
        $this->assertSame(1, TrackExport::count());

        // Formato diferente → exportação nova
        $this->actingAs($user)
            ->getJson(route('tracks.exportAudio', [$project, $chapter, $track]).'?format=flac')
            ->assertOk();

        $this->assertSame(2, TrackExport::count());
        $this->assertSame('flac', TrackExport::latest('id')->first()->options['format']);
    }
}
