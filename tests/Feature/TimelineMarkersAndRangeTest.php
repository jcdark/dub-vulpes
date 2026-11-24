<?php

namespace Tests\Feature;

use App\Jobs\ExportChapterVideo;
use App\Jobs\MixdownChapterAudio;
use App\Models\Chapter;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Marcadores da timeline (linha azul nomeada), trecho exportado
 * (inicial/final) e regressão do bug crítico do 20/11/2026: syncClips/
 * autosave NUNCA zeram media_offset (o offset é o "ponto de corte" da
 * mídia — zerado, o clip voltava a tocar desde o início do arquivo).
 */
class TimelineMarkersAndRangeTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Project, Chapter} */
    private function seedChapter(): array
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => 'projects/1/chapters/1/video.mp4',
            'duration_seconds' => 600,
        ]);

        return [$user, $project, $chapter];
    }

    private function seedAudioClip(Chapter $chapter, string $path, float $start, float $end, float $offset = 0): TrackClip
    {
        $track = $chapter->tracks()->firstWhere('type', 'audio')
            ?? $chapter->tracks()->create(['type' => 'audio', 'name' => 'Áudio']);

        return $track->clips()->create([
            'start_time' => $start,
            'end_time' => $end,
            'media_path' => $path,
            'media_offset' => $offset,
            'is_generated' => true,
        ]);
    }

    // ---- Marcadores ----

    public function test_cria_e_remove_marcador(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();

        $response = $this->actingAs($user)->postJson(
            route('chapters.markers.store', [$project, $chapter]),
            ['time' => 189.25, 'name' => 'Cena 2'],
        );

        $response->assertOk();
        $marker = $response->json('marker');
        $this->assertSame(189.25, $marker['time']);
        $this->assertSame('Cena 2', $marker['name']);

        $this->actingAs($user)
            ->deleteJson(route('chapters.markers.destroy', [$project, $chapter, $marker['id']]))
            ->assertOk();

        $this->assertDatabaseMissing('timeline_markers', ['id' => $marker['id']]);
    }

    public function test_marcador_valida_nome_e_outro_usuario_nao_remove(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $outro = User::factory()->create();

        $this->actingAs($user)->postJson(
            route('chapters.markers.store', [$project, $chapter]),
            ['time' => 10, 'name' => ''],
        )->assertStatus(422);

        $marker = \App\Models\TimelineMarker::create([
            'chapter_id' => $chapter->id,
            'user_id' => $user->id,
            'time' => 10,
            'name' => 'Ponto',
        ]);

        $this->actingAs($outro)
            ->deleteJson(route('chapters.markers.destroy', [$project, $chapter, $marker]))
            ->assertStatus(403);
    }

    // ---- Regressão do bug crítico: media_offset nunca zerado ----

    public function test_sync_clips_preserva_media_offset_ausente_no_payload(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        Storage::fake('public');
        // Undo de payload antigo (sem media_offset): o offset tem de ficar
        // como está no banco — zerar fazia o clip tocar desde o início
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 100, 110, 5.074);

        $this->actingAs($user)->postJson(
            route('tracks.syncClips', [$project, $chapter, $clip->track]),
            ['clips' => [['id' => $clip->id, 'start_time' => 90, 'end_time' => 100]]],
        )->assertOk();

        $this->assertDatabaseHas('track_clips', [
            'id' => $clip->id,
            'start_time' => 90,
            'media_offset' => 5.074,
        ]);
    }

    public function test_sync_clips_aplica_media_offset_enviado(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 100, 110, 5.074);

        $this->actingAs($user)->postJson(
            route('tracks.syncClips', [$project, $chapter, $clip->track]),
            ['clips' => [['id' => $clip->id, 'start_time' => 90, 'end_time' => 100, 'media_offset' => 7.5]]],
        )->assertOk();

        $this->assertDatabaseHas('track_clips', ['id' => $clip->id, 'media_offset' => 7.5]);
    }

    public function test_autosave_preserva_media_offset_ausente(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 100, 110, 5.074);

        $this->actingAs($user)->postJson(
            route('tracks.autosave', [$project, $chapter]),
            ['tracks' => [[
                'id' => $clip->track->id,
                'name' => $clip->track->name,
                'is_muted' => false,
                'volume' => 1,
                'position' => 0,
                'clips' => [['id' => $clip->id, 'start_time' => 95, 'end_time' => 105]],
            ]]],
        )->assertOk();

        $this->assertDatabaseHas('track_clips', [
            'id' => $clip->id,
            'start_time' => 95,
            'media_offset' => 5.074,
        ]);
    }

    // ---- Trecho exportado (inicial/final) ----

    public function test_export_video_aceita_trecho_e_grava_no_meta(): void
    {
        Bus::fake([ExportChapterVideo::class]);
        [$user, $project, $chapter] = $this->seedChapter();

        $this->actingAs($user)->postJson(
            route('chapters.videoExport', [$project, $chapter]),
            ['start' => 120, 'end' => 420],
        )->assertOk();

        Bus::assertDispatched(ExportChapterVideo::class);
        $export = \App\Models\ChapterExport::latest('id')->first();
        $this->assertNotNull($export);
        // meta vem de json_encode: floats "inteiros" voltam como int
        $this->assertSame(120.0, (float) $export->meta['range']['start']);
        $this->assertSame(420.0, (float) $export->meta['range']['end']);
    }

    public function test_export_video_rejeita_trecho_invertido(): void
    {
        Bus::fake([ExportChapterVideo::class]);
        [$user, $project, $chapter] = $this->seedChapter();

        $this->actingAs($user)->postJson(
            route('chapters.videoExport', [$project, $chapter]),
            ['start' => 420, 'end' => 120],
        )->assertStatus(422);

        Bus::assertNotDispatched(ExportChapterVideo::class);
    }

    public function test_mixdown_aceita_trecho_e_grava_no_meta(): void
    {
        Storage::fake('public');
        Bus::fake([MixdownChapterAudio::class]);
        [$user, $project, $chapter] = $this->seedChapter();
        Storage::disk('public')->put('audio/a.mp3', 'x');
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 0, 600);

        $this->actingAs($user)->postJson(
            route('chapters.mixdown', [$project, $chapter]),
            ['start' => 100, 'end' => 300],
        )->assertOk();

        Bus::assertDispatched(MixdownChapterAudio::class);
        $export = \App\Models\ChapterExport::latest('id')->first();
        $this->assertNotNull($export);
        $this->assertSame(100.0, (float) $export->meta['range']['start']);
        $this->assertSame(300.0, (float) $export->meta['range']['end']);
        $this->assertSame($clip->id, $clip->refresh()->id); // smoke: clip intacto
    }

    // ---- Salvar Áudio de faixa: faixas importadas podem ter timestamps
    // NULL — o cache de exportação não pode lançar
    // "Illegal operator and value combination" (bug do 22/11/2026)

    public function test_export_audio_funciona_com_faixa_sem_timestamps(): void
    {
        Bus::fake([\App\Jobs\ExportTrackAudio::class]);
        [$user, $project, $chapter] = $this->seedChapter();
        Storage::fake('public');
        Storage::disk('public')->put('audio/a.mp3', 'x');
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 0, 10);

        // Faixa importada: timestamps nulos (o autosave não os preenche)
        \Illuminate\Support\Facades\DB::table('tracks')
            ->where('id', $clip->track->id)
            ->update(['updated_at' => null, 'created_at' => null]);
        $track = $clip->track->refresh();
        $this->assertNull($track->updated_at);

        $this->actingAs($user)
            ->get(route('tracks.exportAudio', [$project, $chapter, $track]))
            ->assertOk();

        Bus::assertDispatched(\App\Jobs\ExportTrackAudio::class);
    }

    // ---- Salvar Áudio de faixa COM trecho selecionado (bug do 24/11/2026):
    // o export de faixa ignorava start/end e salvava a faixa inteira ----

    public function test_export_audio_de_faixa_grava_trecho_nas_options(): void
    {
        Bus::fake([\App\Jobs\ExportTrackAudio::class]);
        [$user, $project, $chapter] = $this->seedChapter();
        Storage::fake('public');
        Storage::disk('public')->put('audio/a.mp3', 'x');
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 0, 600);

        $this->actingAs($user)
            ->get(route('tracks.exportAudio', [$project, $chapter, $clip->track]).'?start=120&end=180')
            ->assertOk();

        Bus::assertDispatched(\App\Jobs\ExportTrackAudio::class);
        $export = \App\Models\TrackExport::latest('id')->first();
        $this->assertNotNull($export);
        $this->assertSame(120.0, (float) $export->options['range']['start']);
        $this->assertSame(180.0, (float) $export->options['range']['end']);
    }

    public function test_export_audio_de_faixa_rejeita_trecho_invertido(): void
    {
        Bus::fake([\App\Jobs\ExportTrackAudio::class]);
        [$user, $project, $chapter] = $this->seedChapter();
        Storage::fake('public');
        Storage::disk('public')->put('audio/a.mp3', 'x');
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 0, 600);

        $this->actingAs($user)
            ->getJson(route('tracks.exportAudio', [$project, $chapter, $clip->track]).'?start=180&end=120')
            ->assertStatus(422);

        Bus::assertNotDispatched(\App\Jobs\ExportTrackAudio::class);
    }

    public function test_export_audio_de_faixa_sem_trecho_nao_grava_range(): void
    {
        Bus::fake([\App\Jobs\ExportTrackAudio::class]);
        [$user, $project, $chapter] = $this->seedChapter();
        Storage::fake('public');
        Storage::disk('public')->put('audio/a.mp3', 'x');
        $clip = $this->seedAudioClip($chapter, 'audio/a.mp3', 0, 600);

        $this->actingAs($user)
            ->get(route('tracks.exportAudio', [$project, $chapter, $clip->track]))
            ->assertOk();

        $export = \App\Models\TrackExport::latest('id')->first();
        $this->assertNotNull($export);
        $this->assertArrayNotHasKey('range', $export->options);
    }

    // ---- ChapterAudioMix com trecho ----

    public function test_mix_com_trecho_relativiza_delays_e_descarta_fora_do_range(): void
    {
        Storage::fake('public');
        [$user, $project, $chapter] = $this->seedChapter();
        Storage::disk('public')->put('audio/dentro.mp3', 'x');
        Storage::disk('public')->put('audio/meio.mp3', 'x');
        Storage::disk('public')->put('audio/fora.mp3', 'x');

        $this->seedAudioClip($chapter, 'audio/dentro.mp3', 0, 100); // cabe inteiro no range
        $this->seedAudioClip($chapter, 'audio/meio.mp3', 80, 200, 10); // atravessa o fim
        $this->seedAudioClip($chapter, 'audio/fora.mp3', 300, 400); // totalmente fora

        $mix = \App\Services\ChapterAudioMix::build($chapter->refresh(), 0, 44100, 50, 150);

        $this->assertNotNull($mix);
        // Mídias entram via movie DENTRO do filtro (sem `-i` na linha de
        // comando — ela estourava o limite do Windows com dezenas de inputs)
        $this->assertSame([], $mix['inputs']);
        $this->assertStringContainsString('movie=filename=audio/dentro.mp3', $mix['filter_complex']);
        $this->assertStringContainsString('movie=filename=audio/meio.mp3', $mix['filter_complex']);
        $this->assertStringNotContainsString('fora.mp3', $mix['filter_complex']);
        // O ffmpeg precisa rodar com o disco public como cwd
        $this->assertSame(Storage::disk('public')->path('/'), $mix['cwd']);

        // Clip que atravessa o fim: janela da mídia recortada (offset 10,
        // duração visível 70) e delay relativo ao início do trecho (80-50)
        $this->assertStringContainsString('atrim=start=10:duration=70', $mix['filter_complex']);
        $this->assertStringContainsString('adelay=30000:all=1', $mix['filter_complex']);
        // Clip que começa antes do range: a janela da mídia começa em 50
        $this->assertStringContainsString('atrim=start=50:duration=50', $mix['filter_complex']);

        // Duração total = tamanho do trecho; cada clip é preenchido até ela
        // com apad. NÃO pode haver atrim DEPOIS do amix: ele truncava o mix
        // no delay do 1º clip (bug do ffmpeg — mixdown do cap 85, 24/11/2026)
        $this->assertSame(100.0, $mix['total_duration']);
        $this->assertStringContainsString('apad=whole_dur=100.000', $mix['filter_complex']);
        $this->assertStringNotContainsString('normalize=0,atrim', $mix['filter_complex']);
    }
}
