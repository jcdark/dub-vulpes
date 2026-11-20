<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\User;
use App\Models\Voice;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GenerateAudioEnginesTest extends TestCase
{
    use RefreshDatabase;

    protected FakeEngineProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->fake = new FakeEngineProvider;
        config(['engines.tts.fish' => [
            'label' => 'Fish Audio',
            'kind' => 'cloud',
            'provider' => fn () => $this->fake,
        ]]);
    }

    /** @return array{User, Project, Chapter, Track, Track, TrackClip} */
    protected function seedChapter(): array
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);
        $subtitleTrack = Track::create(['chapter_id' => $chapter->id, 'type' => 'subtitle', 'name' => 'Legenda']);
        $audioTrack = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Locução']);
        $clip = TrackClip::create([
            'track_id' => $subtitleTrack->id,
            'start_time' => 1.0,
            'end_time' => 4.0,
            'content' => 'Olá mundo',
        ]);

        return [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip];
    }

    public function test_generates_audio_without_engine_field_using_default(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-123']);

        $response = $this->actingAs($user)->post(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá mundo', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $response->assertRedirect();
        $this->assertSame(1, $this->fake->calls);
        $this->assertSame('normal', $this->fake->lastStyle);

        $audioClip = $audioTrack->clips()->first();
        $this->assertNotNull($audioClip);
        $this->assertSame('Olá mundo', $audioClip->content);
        $this->assertSame($voice->id, $audioClip->voice_id);
        $this->assertTrue((bool) $audioClip->is_generated);
        $this->assertTrue(Storage::disk('public')->exists($audioClip->media_path));
        $this->assertSame('FAKE-MP3-BYTES', Storage::disk('public')->get($audioClip->media_path));
    }

    public function test_passes_engine_and_style_to_provider(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-123']);

        $this->actingAs($user)->post(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'engine' => 'fish', 'style' => 'calmo'],
        )->assertRedirect();

        $this->assertSame(1, $this->fake->calls);
        $this->assertSame('calmo', $this->fake->lastStyle);
    }

    public function test_rejects_unknown_engine(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-123']);

        $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'engine' => 'inexistente'],
        )->assertStatus(422);

        $this->assertSame(0, $this->fake->calls);
    }

    public function test_rejects_style_invalid_for_engine(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-123']);

        $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'style' => 'alienigena'],
        )->assertStatus(422);

        $this->assertSame(0, $this->fake->calls);
    }

    public function test_stores_prosody_and_passes_it_to_provider(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-123']);

        $this->actingAs($user)->post(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'engine' => 'fish', 'speed' => 1.25, 'pitch' => -3],
        )->assertRedirect();

        $this->assertSame(1, $this->fake->calls);
        // Job assíncrono (sync nos testes) repassa velocidade/tom ao provider
        $this->assertSame(['speed' => 1.25, 'pitch' => -3.0], $this->fake->lastProsody);

        $generation = \App\Models\ClipGeneration::latest('id')->first();
        $this->assertNotNull($generation);
        $this->assertSame(1.25, $generation->speed);
        $this->assertSame(-3.0, $generation->pitch);
    }

    public function test_rejects_prosody_out_of_range(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-123']);

        // Velocidade fora do range do prosody da API Fish (0.5–2.0)
        $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'speed' => 3],
        )->assertStatus(422);

        // Tom fora de ±12 semitons
        $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'pitch' => 13],
        )->assertStatus(422);

        $this->assertSame(0, $this->fake->calls);
    }

    public function test_regenerate_stores_prosody_and_passes_it_to_provider(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-123']);
        // Regeneração exige clip de áudio com texto e áudio gerados
        $audioClip = TrackClip::create([
            'track_id' => $audioTrack->id,
            'start_time' => 1.0,
            'end_time' => 4.0,
            'content' => 'Olá mundo',
            'media_path' => 'audio/velho.mp3',
            'is_generated' => true,
        ]);

        $this->actingAs($user)->post(
            route('clips.regenerateAudio', [$project, $chapter, $audioTrack, $audioClip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'engine' => 'fish', 'speed' => 0.75, 'pitch' => 5],
        )->assertRedirect();

        $this->assertSame(1, $this->fake->calls);
        $this->assertSame(['speed' => 0.75, 'pitch' => 5.0], $this->fake->lastProsody);

        $generation = \App\Models\ClipGeneration::latest('id')->first();
        $this->assertNotNull($generation);
        $this->assertSame(0.75, $generation->speed);
        $this->assertSame(5.0, $generation->pitch);
    }

    public function test_returns_422_with_legacy_message_when_voice_not_bound(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => null]);
        $this->fake->throwBound = new VoiceNotBoundException('fish');

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $response->assertStatus(422);
        $this->assertSame('O locutor selecionado não possui voz no Fish Audio.', $response->json('message'));
    }
}
