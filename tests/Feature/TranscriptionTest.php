<?php

namespace Tests\Feature;

use App\Jobs\TranscribeChapterAudio;
use App\Models\Chapter;
use App\Models\ChapterTranscription;
use App\Models\Project;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TranscriptionTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Project, Chapter} */
    protected function seedChapter(bool $withAudio = true): array
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => 'projects/1/x.mp4',
            'original_audio_path' => $withAudio ? 'projects/1/chapters/1/audio.flac' : null,
            'duration_seconds' => 120,
        ]);

        return [$user, $project, $chapter];
    }

    protected function seedReadyTranscription(Chapter $chapter): ChapterTranscription
    {
        Storage::fake('public');

        $segments = [
            ['start' => 1.5, 'end' => 3.2, 'text' => 'Olá'],
            ['start' => 4.0, 'end' => 6.1, 'text' => 'Mundo'],
        ];
        $jsonPath = "projects/{$chapter->project_id}/chapters/{$chapter->id}/transcriptions/t.json";
        Storage::disk('public')->put($jsonPath, json_encode(['segments' => $segments]));

        return ChapterTranscription::create([
            'chapter_id' => $chapter->id,
            'user_id' => $chapter->project->user_id,
            'status' => 'ready',
            'model' => 'medium',
            'language' => 'pt',
            'json_path' => $jsonPath,
            'segments_count' => 2,
            'duration_seconds' => 6.1,
            'completed_at' => now(),
        ]);
    }

    public function test_transcribe_dispatches_job(): void
    {
        Queue::fake();
        [$user, $project, $chapter] = $this->seedChapter();

        $response = $this->actingAs($user)->postJson(
            route('chapters.transcribe', [$project, $chapter]),
            ['model' => 'small', 'language' => 'pt'],
        );

        $response->assertOk()->assertJson(['status' => 'processing']);
        $this->assertDatabaseHas('chapter_transcriptions', [
            'chapter_id' => $chapter->id,
            'status' => 'processing',
            'model' => 'small',
        ]);
        Queue::assertPushed(TranscribeChapterAudio::class);
    }

    public function test_transcribe_requires_original_audio(): void
    {
        Queue::fake();
        [$user, $project, $chapter] = $this->seedChapter(withAudio: false);

        $this->actingAs($user)
            ->postJson(route('chapters.transcribe', [$project, $chapter]), [])
            ->assertStatus(422);
    }

    public function test_status_returns_payload(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $transcription = $this->seedReadyTranscription($chapter);

        $this->actingAs($user)
            ->getJson(route('chapters.transcription.status', [$project, $chapter, $transcription]))
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('segments_count', 2)
            ->assertJsonPath('duration_seconds', 6.1);
    }

    public function test_apply_replace_recreates_clips(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $transcription = $this->seedReadyTranscription($chapter);

        $track = Track::create(['chapter_id' => $chapter->id, 'type' => 'subtitle', 'name' => 'Legenda']);
        $track->clips()->create(['start_time' => 99, 'end_time' => 100, 'content' => 'antigo']);

        $response = $this->actingAs($user)->postJson(
            route('chapters.transcription.apply', [$project, $chapter, $transcription]),
            ['track_id' => $track->id, 'mode' => 'replace'],
        );

        $response->assertOk()->assertJson(['created' => 2]);

        $clips = $track->clips()->orderBy('start_time')->get();
        $this->assertCount(2, $clips);
        $this->assertSame(1.5, (float) $clips[0]->start_time);
        $this->assertSame(3.2, (float) $clips[0]->end_time);
        $this->assertSame('Olá', $clips[0]->content);
        $this->assertSame('Mundo', $clips[1]->content);
    }

    public function test_apply_append_adds_to_existing_clips(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $transcription = $this->seedReadyTranscription($chapter);

        $track = Track::create(['chapter_id' => $chapter->id, 'type' => 'subtitle', 'name' => 'Legenda']);
        $track->clips()->create(['start_time' => 99, 'end_time' => 100, 'content' => 'antigo']);

        $this->actingAs($user)
            ->postJson(
                route('chapters.transcription.apply', [$project, $chapter, $transcription]),
                ['track_id' => $track->id, 'mode' => 'append'],
            )->assertOk();

        $this->assertSame(3, $track->clips()->count());
    }

    public function test_apply_without_track_id_always_creates_new_track(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $transcription = $this->seedReadyTranscription($chapter);

        $existing = Track::create(['chapter_id' => $chapter->id, 'type' => 'subtitle', 'name' => 'Legenda']);
        $existing->clips()->create(['start_time' => 50, 'end_time' => 51, 'content' => 'existente']);

        $this->actingAs($user)
            ->postJson(
                route('chapters.transcription.apply', [$project, $chapter, $transcription]),
                ['mode' => 'replace'],
            )->assertOk();

        $tracks = $chapter->tracks()->where('type', 'subtitle')->orderBy('id')->get();
        $this->assertSame(2, $tracks->count());
        $this->assertSame('Legenda (transcrição)', $tracks->last()->name);
        $this->assertSame(2, $tracks->last()->clips()->count());

        // a faixa pré-existente (não transcrita) permanece intacta
        $this->assertSame(1, $existing->clips()->count());
        $this->assertSame('existente', $existing->clips()->first()->content);
    }

    public function test_other_user_cannot_access(): void
    {
        [$user, $project, $chapter] = $this->seedChapter();
        $transcription = $this->seedReadyTranscription($chapter);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)
            ->postJson(route('chapters.transcription.apply', [$project, $chapter, $transcription]), ['mode' => 'replace'])
            ->assertStatus(403);
    }
}
